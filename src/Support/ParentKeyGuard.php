<?php

namespace Siberfx\Typesense\Support;

use InvalidArgumentException;

/**
 * Refuses to sign a scoped search key with the client's own (usually admin)
 * API key. A scoped key inherits every permission of its parent key, so one
 * signed with the admin key grants admin access once it leaks to a browser.
 *
 * Only a SHA-256 hash of the client key is kept, never the key itself.
 */
final class ParentKeyGuard
{
    private readonly ?string $clientKeyHash;

    public function __construct(?string $clientKey)
    {
        $this->clientKeyHash = is_string($clientKey) && $clientKey !== '' ? self::hash($clientKey) : null;
    }

    /**
     * @throws InvalidArgumentException When $parentKey is the client's own key.
     */
    public function assertAllowed(string $parentKey): void
    {
        if ($this->clientKeyHash !== null && hash_equals($this->clientKeyHash, self::hash($parentKey))) {
            throw new InvalidArgumentException(
                'Refusing to generate a scoped search key from the client API key. '
                . 'Create a parent key that allows only documents:search and pass that instead.'
            );
        }
    }

    private static function hash(string $key): string
    {
        return hash('sha256', $key);
    }
}
