<?php

namespace Siberfx\Typesense\Support;

use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Container\Container;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Siberfx\Typesense\Http\TypesenseHttpClient;
use Typesense\Exceptions\ConfigError;

/**
 * Turns the package's connection config into the settings array the
 * Typesense PHP client receives. Every client the package builds (the Scout
 * client, scoped-search clients and standalone connections) goes through here.
 */
final class ClientSettings
{
    /** Seconds to wait for a connection to a node. */
    public const DEFAULT_CONNECT_TIMEOUT = 2.0;

    /** Seconds a whole request may take (imports with embeddings can be slow). */
    public const DEFAULT_REQUEST_TIMEOUT = 60.0;

    /**
     * @param  array  $settings  Connection settings, e.g. `scout.typesense.client-settings`.
     * @param  array  $options  The `typesense` config (rate limiting, logging, ...).
     */
    public static function prepare(array $settings, array $options = []): array
    {
        $settings['api_key'] = self::resolveApiKey($settings);
        unset($settings['api_key_file']);

        $problems = self::problems($settings);
        if ($problems !== []) {
            throw new ConfigError('Invalid Typesense configuration: '.implode(' ', $problems));
        }

        // An application-supplied HTTP client is used as-is.
        if (! isset($settings['client'])) {
            $settings['client'] = self::httpClient($options, $settings);
        }

        return $settings;
    }

    /**
     * Describe what is wrong with resolved client settings (empty when valid).
     *
     * @return list<string>
     */
    public static function problems(array $settings): array
    {
        $problems = [];

        if (! is_string($settings['api_key'] ?? null) || $settings['api_key'] === '') {
            $problems[] = 'No API key: set api_key (TYPESENSE_API_KEY) or api_key_file (TYPESENSE_API_KEY_FILE).';
        }

        $nodes = $settings['nodes'] ?? null;
        if (! is_array($nodes) || $nodes === []) {
            $problems[] = 'No nodes are configured (TYPESENSE_HOST).';
        } else {
            foreach (array_values($nodes) as $index => $node) {
                array_push($problems, ...self::nodeProblems($node, "nodes.{$index}"));
            }
        }

        if (! empty($settings['nearest_node'])) {
            array_push($problems, ...self::nodeProblems($settings['nearest_node'], 'nearest_node'));
        }

        foreach (['connection_timeout_seconds' => true, 'request_timeout_seconds' => true, 'healthcheck_interval_seconds' => false,
            'num_retries' => false, 'retry_interval_seconds' => false] as $key => $mustBePositive) {
            $value = $settings[$key] ?? null;

            if ($value === null || $value === '') {
                continue;
            }

            if (! is_numeric($value) || ($mustBePositive ? $value <= 0 : $value < 0)) {
                $problems[] = sprintf('%s must be a %s number, got [%s].', $key, $mustBePositive ? 'positive' : 'non-negative', is_scalar($value) ? $value : get_debug_type($value));
            }
        }

        return $problems;
    }

    /**
     * @return list<string>
     */
    private static function nodeProblems(mixed $node, string $path): array
    {
        if (! is_array($node)) {
            return ["{$path} must be an array with host, port and protocol."];
        }

        $problems = [];

        if (! is_string($node['host'] ?? null) || trim($node['host']) === '') {
            $problems[] = "{$path}.host is empty.";
        }

        $port = $node['port'] ?? null;
        if (filter_var($port, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]) === false) {
            $problems[] = sprintf('%s.port must be between 1 and 65535, got [%s].', $path, is_scalar($port) ? $port : get_debug_type($port));
        }

        if (! in_array($node['protocol'] ?? null, ['http', 'https'], true)) {
            $problems[] = sprintf('%s.protocol must be http or https, got [%s].', $path, is_scalar($node['protocol'] ?? null) ? $node['protocol'] : get_debug_type($node['protocol'] ?? null));
        }

        return $problems;
    }

    /**
     * The HTTP client every Typesense request goes through (rate-limit retries,
     * logging).
     */
    public static function httpClient(array $options = [], array $settings = []): TypesenseHttpClient
    {
        $logging = is_array($options['logging'] ?? null) ? $options['logging'] : [];
        [$connect, $request] = self::timeouts($settings);

        return new TypesenseHttpClient(
            // typesense-php does not apply connection_timeout_seconds itself, and a
            // discovered Guzzle client has no timeout at all, so set both here.
            new GuzzleClient(['connect_timeout' => $connect, 'timeout' => $request]),
            is_array($options['rate_limit'] ?? null) ? $options['rate_limit'] : [],
            logger: self::logger($logging),
            logging: $logging,
        );
    }

    /**
     * The effective timeouts in seconds: [connect, whole request].
     *
     * @return array{0: float, 1: float}
     */
    public static function timeouts(array $settings): array
    {
        $connect = $settings['connection_timeout_seconds'] ?? null;
        $request = $settings['request_timeout_seconds'] ?? null;

        return [
            is_numeric($connect) && $connect > 0 ? (float) $connect : self::DEFAULT_CONNECT_TIMEOUT,
            is_numeric($request) && $request > 0 ? (float) $request : self::DEFAULT_REQUEST_TIMEOUT,
        ];
    }

    /**
     * The log channel for Typesense requests, when logging is enabled and the
     * application has a log manager.
     */
    public static function logger(array $logging): ?LoggerInterface
    {
        if (filter_var($logging['enabled'] ?? false, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) !== true) {
            return null;
        }

        $container = Container::getInstance();

        if (! $container->bound('log')) {
            return null;
        }

        $log = $container->make('log');
        $channel = $logging['channel'] ?? null;

        $logger = is_string($channel) && $channel !== '' && method_exists($log, 'channel') ? $log->channel($channel) : $log;

        return $logger instanceof LoggerInterface ? $logger : null;
    }

    /**
     * The API key: `api_key` when set, otherwise the contents of `api_key_file`.
     *
     * The file is read when the client is built, so `config:cache` stores only
     * its path. Surrounding whitespace (a trailing newline) is removed.
     */
    public static function resolveApiKey(array $settings): mixed
    {
        $key = $settings['api_key'] ?? null;

        if (is_string($key) && $key !== '') {
            return $key;
        }

        $file = $settings['api_key_file'] ?? null;

        if (! is_string($file) || $file === '') {
            return $key;
        }

        if (! is_file($file) || ! is_readable($file)) {
            throw new InvalidArgumentException("The Typesense api_key_file [{$file}] does not exist or is not readable.");
        }

        $contents = trim((string) file_get_contents($file));

        if ($contents === '') {
            throw new InvalidArgumentException("The Typesense api_key_file [{$file}] is empty.");
        }

        return $contents;
    }
}
