<?php

namespace Siberfx\Typesense\Tests\Unit;

use LogicException;
use Siberfx\Typesense\Standalone\TypesenseConnection;
use Siberfx\Typesense\Typesense;
use Typesense\Client;

function secretClient(): Client
{
    return new Client([
        'api_key' => 'top-secret-admin-key',
        'nodes' => [['host' => 'localhost', 'port' => '8108', 'protocol' => 'http']],
    ]);
}

test('a standalone connection cannot be serialized', function () {
    serialize(new TypesenseConnection(secretClient()));
})->throws(LogicException::class, 'cannot be serialized');

test('the scout wrapper cannot be serialized', function () {
    serialize(new Typesense(secretClient()));
})->throws(LogicException::class, 'cannot be serialized');

test('dumps do not expose the api key', function () {
    $connection = new TypesenseConnection(secretClient(), ['host' => 'search.example.com']);

    ob_start();
    var_dump($connection, new Typesense(secretClient(), 'top-secret-admin-key'));
    $dump = ob_get_clean();

    expect($dump)->not->toContain('top-secret-admin-key');
    expect($dump)->toContain('Typesense\Client hidden');
    expect($dump)->toContain('search.example.com');
});
