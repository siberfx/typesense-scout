<?php

namespace Siberfx\Typesense\Tests\Unit;

use Siberfx\Typesense\Classes\CollectionIndexCache;
use Siberfx\Typesense\Typesense;
use Typesense\Client;
use Typesense\Collection;

trait CollectionIndexCacheTestHelpers
{
    protected function collection(): Collection
    {
        return $this->createStub(Collection::class);
    }
}

uses(CollectionIndexCacheTestHelpers::class);

test('resolves each collection once', function () {
    $cache = new CollectionIndexCache;
    $calls = 0;
    $resolve = function () use (&$calls) {
        $calls++;

        return $this->collection();
    };

    $first = $cache->remember('todos', $resolve);
    $second = $cache->remember('todos', $resolve);

    expect($second)->toBe($first);
    expect($calls)->toBe(1);
});

test('keeps collections separate by name', function () {
    $cache = new CollectionIndexCache;

    $todos = $cache->remember('todos', fn () => $this->collection());
    $users = $cache->remember('users', fn () => $this->collection());

    expect($users)->not->toBe($todos);
});

test('forget makes the next lookup resolve again', function () {
    $cache = new CollectionIndexCache;
    $cache->remember('todos', fn () => $this->collection());

    $cache->forget('todos');
    $fresh = $this->collection();

    expect($cache->remember('todos', fn () => $fresh))->toBe($fresh);
});

test('forget of an unknown name is a no op', function () {
    $cache = new CollectionIndexCache;

    $cache->forget('never-seen');

    expect($cache->remember('never-seen', fn () => $this->collection()))->toBeInstanceOf(Collection::class);
});

test('forget all clears every entry', function () {
    $cache = new CollectionIndexCache;
    $cache->remember('todos', fn () => $this->collection());
    $cache->remember('users', fn () => $this->collection());

    $cache->forgetAll();

    $calls = 0;
    $count = function () use (&$calls) {
        $calls++;

        return $this->collection();
    };
    $cache->remember('todos', $count);
    $cache->remember('users', $count);

    expect($calls)->toBe(2);
});

test('a handle is resolved again once its ttl has passed', function () {
    $now = 1000.0;
    $cache = new CollectionIndexCache(60, function () use (&$now) {
        return $now;
    });
    $calls = 0;
    $resolve = function () use (&$calls) {
        $calls++;

        return $this->collection();
    };

    $cache->remember('todos', $resolve);
    $now += 59;
    $cache->remember('todos', $resolve);
    expect($calls)->toBe(1);

    $now += 2;
    $cache->remember('todos', $resolve);
    expect($calls)->toBe(2);
});

test('the typesense wrapper can forget every cached collection', function () {
    $cache = new CollectionIndexCache;
    $typesense = new Typesense(
        new Client(['api_key' => 'xyz', 'nodes' => [['host' => 'localhost', 'port' => '8108', 'protocol' => 'http']]]),
        null,
        $cache,
    );
    $calls = 0;
    $resolve = function () use (&$calls) {
        $calls++;

        return $this->collection();
    };

    $cache->remember('a', $resolve);
    $cache->remember('b', $resolve);
    $typesense->forgetAllCollections();
    $cache->remember('a', $resolve);
    $cache->remember('b', $resolve);

    expect($calls)->toBe(4);
});
