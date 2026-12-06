<?php

namespace Siberfx\Typesense\Tests\Unit;

use InvalidArgumentException;
use Siberfx\Typesense\Standalone\TypesenseConnection;
use Siberfx\Typesense\Standalone\TypesenseManager;
use Siberfx\Typesense\Typesense;
use Typesense\Client;

function guardedClient(): Client
{
    return new Client([
        'api_key' => 'admin-key',
        'nodes' => [['host' => 'localhost', 'port' => '8108', 'protocol' => 'http']],
    ]);
}

test('the scout wrapper refuses its own api key as the parent key', function () {
    (new Typesense(guardedClient(), 'admin-key'))->generateScopedSearchKey('admin-key', ['filter_by' => 'tenant:1']);
})->throws(InvalidArgumentException::class, 'documents:search');

test('the scout wrapper signs with a different parent key', function () {
    $key = (new Typesense(guardedClient(), 'admin-key'))->generateScopedSearchKey('search-key', ['filter_by' => 'tenant:1']);

    expect($key)->not->toBeEmpty();
});

test('a standalone connection refuses its own api key as the parent key', function () {
    (new TypesenseConnection(guardedClient(), [], 'admin-key'))->browserCredentials('admin-key');
})->throws(InvalidArgumentException::class, 'documents:search');

test('connections from the manager know their own key', function () {
    $manager = TypesenseManager::fromConfig([
        'default' => 'main',
        'connections' => ['main' => [
            'api_key' => 'admin-key',
            'nodes' => [['host' => 'localhost', 'port' => '8108', 'protocol' => 'http']],
        ]],
    ]);

    expect(fn () => $manager->connection()->generateScopedSearchKey('admin-key', []))
        ->toThrow(InvalidArgumentException::class);
    expect($manager->connection()->generateScopedSearchKey('search-key', []))->not->toBeEmpty();
});

test('the client key is not kept in plain text', function () {
    $typesense = new Typesense(guardedClient(), 'admin-key');
    $guard = (new \ReflectionProperty(Typesense::class, 'parentKeyGuard'))->getValue($typesense);

    expect(serialize((array) $guard))->not->toContain('admin-key');
});
