<?php

namespace Siberfx\Typesense\Tests\Support;

use ArrayAccess;
use Illuminate\Support\Arr;

/**
 * Minimal stand-in for Laravel's config repository (the package does not
 * depend on illuminate/config).
 */
class ArrayConfig implements ArrayAccess
{
    public function __construct(private array $items = [])
    {
    }

    public function get($key, $default = null): mixed
    {
        return Arr::get($this->items, $key, $default);
    }

    public function set($key, $value = null): void
    {
        Arr::set($this->items, $key, $value);
    }

    public function offsetExists(mixed $key): bool
    {
        return Arr::has($this->items, $key);
    }

    public function offsetGet(mixed $key): mixed
    {
        return $this->get($key);
    }

    public function offsetSet(mixed $key, mixed $value): void
    {
        $this->set($key, $value);
    }

    public function offsetUnset(mixed $key): void
    {
        Arr::forget($this->items, $key);
    }
}
