<?php

namespace Siberfx\Typesense\Concerns;

use LogicException;

/**
 * For objects that hold a Typesense client: the client carries the API key,
 * so the object refuses to be serialized (into a cache, a queued job or a
 * session) and dumps show only the class names of the objects it holds.
 */
trait HidesClientSecrets
{
    public function __serialize(): array
    {
        throw new LogicException(static::class.' holds a Typesense client with its API key and cannot be serialized. Resolve it from the container where it is needed instead.');
    }

    public function __unserialize(array $data): void
    {
        throw new LogicException(static::class.' cannot be unserialized.');
    }

    public function __debugInfo(): array
    {
        return array_map(
            static fn (mixed $value): mixed => is_object($value) ? '['.$value::class.' hidden]' : $value,
            get_object_vars($this),
        );
    }
}
