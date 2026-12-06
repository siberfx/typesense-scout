<?php

namespace Siberfx\Typesense\Support;

use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Container\Container;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Siberfx\Typesense\Http\TypesenseHttpClient;

/**
 * Turns the package's connection config into the settings array the
 * Typesense PHP client receives. Every client the package builds (the Scout
 * client, scoped-search clients and standalone connections) goes through here.
 */
final class ClientSettings
{
    /**
     * @param array $settings Connection settings, e.g. `scout.typesense.client-settings`.
     * @param array $options  The `typesense` config (rate limiting, logging, ...).
     */
    public static function prepare(array $settings, array $options = []): array
    {
        $settings['api_key'] = self::resolveApiKey($settings);
        unset($settings['api_key_file']);

        // An application-supplied HTTP client is used as-is.
        if (! isset($settings['client'])) {
            $settings['client'] = self::httpClient($options);
        }

        return $settings;
    }

    /**
     * The HTTP client every Typesense request goes through (rate-limit retries,
     * logging).
     */
    public static function httpClient(array $options = []): TypesenseHttpClient
    {
        $logging = is_array($options['logging'] ?? null) ? $options['logging'] : [];

        return new TypesenseHttpClient(
            new GuzzleClient(),
            is_array($options['rate_limit'] ?? null) ? $options['rate_limit'] : [],
            logger: self::logger($logging),
            logging: $logging,
        );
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
