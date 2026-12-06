<?php

namespace Siberfx\Typesense\Tests\Unit;

use GuzzleHttp\Psr7\Response;
use LogicException;
use Siberfx\Typesense\Classes\SearchResult;
use Siberfx\Typesense\Standalone\TypesenseConnection;
use Siberfx\Typesense\Tests\Support\FakeHttpClient;
use Typesense\Client;

function searchResponse(): array
{
    return [
        'found' => 2,
        'out_of' => 10,
        'page' => 1,
        'search_time_ms' => 3,
        'hits' => [
            ['document' => ['id' => '7', 'title' => 'Dune']],
            ['document' => ['id' => '9', 'title' => 'Emma']],
        ],
        'facet_counts' => [
            ['field_name' => 'genre', 'counts' => [['value' => 'sf', 'count' => 1], ['value' => 'classic', 'count' => 1]]],
        ],
    ];
}

test('a search response is read into typed fields', function () {
    $result = SearchResult::fromArray(searchResponse());

    expect($result->found)->toBe(2);
    expect($result->outOf)->toBe(10);
    expect($result->searchTimeMs)->toBe(3);
    expect($result->ids())->toBe(['7', '9']);
    expect($result->documents()[0]['title'])->toBe('Dune');
    expect($result->facet('genre'))->toBe(['sf' => 1, 'classic' => 1]);
    expect($result->facet('missing'))->toBe([]);
    expect($result)->toHaveCount(2);
    expect($result->isEmpty())->toBeFalse();
});

test('grouped results expose the first hit of each group', function () {
    $result = SearchResult::fromArray([
        'found' => 2,
        'grouped_hits' => [
            ['group_key' => ['a'], 'hits' => [['document' => ['id' => '1']], ['document' => ['id' => '2']]]],
            ['group_key' => ['b'], 'hits' => [['document' => ['id' => '3']]]],
        ],
    ]);

    expect($result->ids())->toBe(['1', '3']);
    expect($result)->toHaveCount(2);
});

test('array access reads the raw response and is read-only', function () {
    $result = SearchResult::fromArray(searchResponse());

    expect($result['found'])->toBe(2);
    expect(isset($result['hits']))->toBeTrue();
    expect($result->toArray())->toBe(searchResponse());
    expect(fn () => $result['found'] = 3)->toThrow(LogicException::class);
});

test('an empty response is safe to read', function () {
    $result = SearchResult::fromArray([]);

    expect($result->isEmpty())->toBeTrue();
    expect($result->documents())->toBe([]);
    expect($result->page)->toBe(1);
});

test('a standalone connection returns a search result', function () {
    $client = new Client([
        'api_key' => 'xyz',
        'nodes' => [['host' => 'localhost', 'port' => '8108', 'protocol' => 'http']],
        'client' => new FakeHttpClient([new Response(200, [], json_encode(searchResponse()))]),
    ]);

    $result = (new TypesenseConnection($client))->searchResult('books', ['q' => 'd', 'query_by' => 'title']);

    expect($result)->toBeInstanceOf(SearchResult::class);
    expect($result->ids())->toBe(['7', '9']);
});
