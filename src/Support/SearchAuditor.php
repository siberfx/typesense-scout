<?php

namespace Siberfx\Typesense\Support;

use Illuminate\Container\Container;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Writes one log entry per Scout search: who searched which collection for
 * what, with which filter, and how many results came back.
 *
 * Search terms can contain personal data; enable this only where an audit
 * trail is required and the log channel's retention matches your policy.
 */
final class SearchAuditor
{
    public function __construct(private readonly LoggerInterface $logger) {}

    /**
     * The auditor for the `typesense.audit` config, or null when auditing is off.
     */
    public static function fromConfig(array $audit): ?self
    {
        if (filter_var($audit['enabled'] ?? false, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) !== true) {
            return null;
        }

        $logger = ClientSettings::logger(['enabled' => true, 'channel' => $audit['channel'] ?? null]);

        return $logger === null ? null : new self($logger);
    }

    /**
     * @param  array  $params  The search parameters sent to Typesense.
     * @param  mixed  $results  The search response.
     */
    public function record(string $collection, array $params, mixed $results, float $durationMs): void
    {
        $this->logger->info('Typesense search', [
            'collection' => $collection,
            'q' => $params['q'] ?? null,
            'query_by' => $params['query_by'] ?? null,
            'filter_by' => ($params['filter_by'] ?? '') !== '' ? $params['filter_by'] : null,
            'page' => $params['page'] ?? null,
            'per_page' => $params['per_page'] ?? null,
            'found' => is_array($results) && isset($results['found']) ? (int) $results['found'] : null,
            'user_id' => self::userId(),
            'duration_ms' => (int) round($durationMs),
        ]);
    }

    private static function userId(): int|string|null
    {
        try {
            $container = Container::getInstance();

            if (! $container->bound('auth')) {
                return null;
            }

            $id = $container->make('auth')->id();

            return is_int($id) || is_string($id) ? $id : null;
        } catch (Throwable) {
            return null;
        }
    }
}
