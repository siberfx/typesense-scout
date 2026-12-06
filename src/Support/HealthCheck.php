<?php

namespace Siberfx\Typesense\Support;

use InvalidArgumentException;
use Throwable;
use Typesense\Client;
use Typesense\Exceptions\ConfigError;
use Typesense\Exceptions\RequestUnauthorized;

/**
 * The checks behind `php artisan typesense:check`: configuration, reachability,
 * API key and the security-relevant settings.
 */
final class HealthCheck
{
    public const PASS = 'pass';

    public const WARN = 'warn';

    public const FAIL = 'fail';

    /**
     * @param  array  $settings  Raw connection settings (before ClientSettings::prepare()).
     * @param  array  $options  The `typesense` config.
     * @param  array  $scoutConfig  The `scout.typesense` config (null when checking a standalone connection).
     * @param  bool  $production  Whether the application runs in production.
     * @return list<array{status: string, check: string, detail: string}>
     */
    public static function run(array $settings, array $options = [], ?array $scoutConfig = null, bool $production = false): array
    {
        $results = [];

        $inlineKey = is_string($settings['api_key'] ?? null) && $settings['api_key'] !== '';

        try {
            $prepared = ClientSettings::prepare($settings, $options);
        } catch (ConfigError|InvalidArgumentException $exception) {
            return [self::result(self::FAIL, 'Configuration', $exception->getMessage())];
        }

        $results[] = self::result(self::PASS, 'Configuration', 'API key, nodes and timeouts are valid.');

        $results[] = $inlineKey
            ? self::result(
                $production ? self::WARN : self::PASS,
                'API key source',
                'api_key (TYPESENSE_API_KEY); it ends up in bootstrap/cache/config.php after config:cache. Consider api_key_file in production.'
            )
            : self::result(self::PASS, 'API key source', 'api_key_file (read when the client is built, not cached).');

        [$connect, $request] = ClientSettings::timeouts($settings);
        $results[] = self::result(
            empty($settings['connection_timeout_seconds']) ? self::WARN : self::PASS,
            'Timeouts',
            sprintf('connect %ss, request %ss%s', $connect, $request, empty($settings['connection_timeout_seconds']) ? ' (connection_timeout_seconds not set; package default)' : '')
        );

        if ($scoutConfig !== null) {
            $results[] = ($scoutConfig['escape_filter_values'] ?? true) === false
                || in_array($scoutConfig['escape_filter_values'] ?? null, ['false', '0', 0], true)
                ? self::result(self::WARN, 'Filter escaping', 'escape_filter_values is off: where() input can change filter_by.')
                : self::result(self::PASS, 'Filter escaping', 'where()/whereIn() values are escaped.');
        }

        $client = new Client($prepared);

        try {
            $health = $client->getHealth()->retrieve();
        } catch (Throwable $exception) {
            $results[] = self::result(self::FAIL, 'Reachable', self::describe($exception));

            return $results;
        }

        $results[] = ($health['ok'] ?? false) === true
            ? self::result(self::PASS, 'Reachable', 'GET /health reports ok.')
            : self::result(self::FAIL, 'Reachable', 'GET /health did not report ok: '.json_encode($health));

        try {
            $collections = $client->getCollections()->retrieve();
            $results[] = self::result(self::PASS, 'API key', sprintf('Accepted; %d collection(s) visible.', count($collections)));
        } catch (RequestUnauthorized $exception) {
            $results[] = self::result(self::FAIL, 'API key', 'Rejected by the server: '.$exception->getMessage());
        } catch (Throwable $exception) {
            $results[] = self::result(self::FAIL, 'API key', self::describe($exception));
        }

        return $results;
    }

    /**
     * @param  list<array{status: string, check: string, detail: string}>  $results
     */
    public static function passed(array $results): bool
    {
        return ! in_array(self::FAIL, array_column($results, 'status'), true);
    }

    /**
     * @return array{status: string, check: string, detail: string}
     */
    private static function result(string $status, string $check, string $detail): array
    {
        return ['status' => $status, 'check' => $check, 'detail' => $detail];
    }

    private static function describe(Throwable $exception): string
    {
        $message = $exception->getMessage();

        return (new \ReflectionClass($exception))->getShortName().($message !== '' ? ": {$message}" : '');
    }
}
