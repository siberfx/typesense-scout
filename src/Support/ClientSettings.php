<?php

namespace Siberfx\Typesense\Support;

use GuzzleHttp\Client as GuzzleClient;
use InvalidArgumentException;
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
     * The HTTP client every Typesense request goes through (rate-limit retries).
     */
    public static function httpClient(array $options = []): TypesenseHttpClient
    {
        return new TypesenseHttpClient(
            new GuzzleClient(),
            is_array($options['rate_limit'] ?? null) ? $options['rate_limit'] : [],
        );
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
