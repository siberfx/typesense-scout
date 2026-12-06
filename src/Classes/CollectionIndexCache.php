<?php

namespace Siberfx\Typesense\Classes;

use Closure;
use Typesense\Collection;

/**
 * Keeps the Typesense collection handles that were already looked up, keyed by
 * collection name, so each search, import or delete does not repeat the
 * "does this collection exist?" request.
 *
 * The cache lives in the PHP process. In long-running workers (queues, Octane)
 * a TTL makes each worker look the collection up again after a while, so a
 * collection dropped and recreated elsewhere is picked up.
 */
final class CollectionIndexCache
{
    /** @var array<string, array{collection: Collection, expires: float|null}> */
    private array $collections = [];

    /** @var Closure(): float */
    private Closure $clock;

    /**
     * @param  int|float|null  $ttlSeconds  How long a handle is kept; null keeps it for the process lifetime.
     * @param  (Closure(): float)|null  $clock  Current time in seconds (replaceable in tests).
     */
    public function __construct(
        private readonly int|float|null $ttlSeconds = null,
        ?Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): float => microtime(true);
    }

    /**
     * Return the cached handle for a collection, resolving it on first use or
     * once its TTL has passed.
     *
     * @param  Closure(): Collection  $resolve
     */
    public function remember(string $name, Closure $resolve): Collection
    {
        $now = ($this->clock)();
        $entry = $this->collections[$name] ?? null;

        if ($entry !== null && ($entry['expires'] === null || $entry['expires'] > $now)) {
            return $entry['collection'];
        }

        $collection = $resolve();

        $this->collections[$name] = [
            'collection' => $collection,
            'expires' => $this->ttlSeconds === null ? null : $now + $this->ttlSeconds,
        ];

        return $collection;
    }

    public function forget(string $name): void
    {
        unset($this->collections[$name]);
    }

    public function forgetAll(): void
    {
        $this->collections = [];
    }
}
