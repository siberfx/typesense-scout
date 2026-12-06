<?php

namespace Siberfx\Typesense\Tests\Unit;

use GuzzleHttp\Psr7\Response;
use Siberfx\Typesense\Standalone\TypesenseConnection;
use Siberfx\Typesense\Support\MultiSearchErrors;
use Siberfx\Typesense\Tests\Support\FakeHttpClient;
use Siberfx\Typesense\Typesense;
use Typesense\Client;
use Typesense\Exceptions\ObjectNotFound;
use Typesense\Exceptions\TypesenseClientError;

function multiSearchClient(array $response): Client
{
    return new Client([
        'api_key' => 'xyz',
        'nodes' => [['host' => 'localhost', 'port' => '8108', 'protocol' => 'http']],
        'client' => new FakeHttpClient([new Response(200, [], json_encode($response))]),
    ]);
}

function partlyFailed(): array
{
    return ['results' => [
        ['found' => 1, 'hits' => [['document' => ['id' => '1']]]],
        ['code' => 404, 'error' => 'Not found.'],
    ]];
}

test('the non-strict multi search returns error entries among the results', function () {
    $response = (new TypesenseConnection(multiSearchClient(partlyFailed())))
        ->multiSearch([['collection' => 'books', 'q' => '*'], ['collection' => 'gone', 'q' => '*']]);

    expect($response['results'][1]['error'])->toBe('Not found.');
});

test('the strict standalone multi search throws for a failed search with its position', function () {
    (new TypesenseConnection(multiSearchClient(partlyFailed())))
        ->multiSearchStrict([['collection' => 'books', 'q' => '*'], ['collection' => 'gone', 'q' => '*']]);
})->throws(ObjectNotFound::class, 'Search #1 failed: Not found.');

test('the strict scout wrapper multi search throws for a failed search', function () {
    (new Typesense(multiSearchClient(partlyFailed())))
        ->multiSearchStrict(['searches' => [['collection' => 'books'], ['collection' => 'gone']]]);
})->throws(ObjectNotFound::class, 'Search #1 failed');

test('a fully successful response is returned unchanged', function () {
    $ok = ['results' => [['found' => 0, 'hits' => []]]];

    expect((new TypesenseConnection(multiSearchClient($ok)))->multiSearchStrict([['collection' => 'books', 'q' => '*']]))
        ->toBe($ok);
});

test('unknown error codes map to the base typesense error', function () {
    $exception = MultiSearchErrors::exceptionFor(['code' => 418, 'error' => 'Teapot']);

    expect($exception::class)->toBe(TypesenseClientError::class);
    expect($exception->getMessage())->toBe('Teapot');
});
