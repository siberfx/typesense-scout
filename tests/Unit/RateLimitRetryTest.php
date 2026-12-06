<?php

namespace Siberfx\Typesense\Tests\Unit;

use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Siberfx\Typesense\Http\TypesenseHttpClient;
use Siberfx\Typesense\Support\ClientSettings;
use Siberfx\Typesense\Tests\Support\FakeHttpClient;
use Typesense\Client;
use Typesense\Exceptions\TypesenseClientError;

function rateLimited(array $headers = [], string $body = '{"message":"Rate limit exceeded."}'): Response
{
    return new Response(429, $headers, $body);
}

function ok(string $body = '{"ok":true}'): Response
{
    return new Response(200, ['Content-Type' => 'application/json'], $body);
}

test('a 429 is retried after the Retry-After seconds', function () {
    $fake = new FakeHttpClient([rateLimited(['Retry-After' => '2']), ok()]);
    $waits = [];
    $client = new TypesenseHttpClient($fake, [], function (float $s) use (&$waits) {
        $waits[] = $s;
    });

    $response = $client->sendRequest(new Request('POST', 'http://localhost/x', [], '{"a":1}'));

    expect($response->getStatusCode())->toBe(200);
    expect($waits)->toBe([2.0]);
    expect($fake->requests)->toHaveCount(2);
    expect((string) $fake->requests[1]->getBody())->toBe('{"a":1}');
});

test('retry_after in the body is used when there is no header', function () {
    $waits = [];
    $client = new TypesenseHttpClient(
        new FakeHttpClient([rateLimited([], '{"retry_after":0.5}'), ok()]),
        [],
        function (float $s) use (&$waits) {
            $waits[] = $s;
        },
    );

    $client->sendRequest(new Request('GET', 'http://localhost/x'));

    expect($waits)->toBe([0.5]);
});

test('retries stop after max_retries and the 429 is returned', function () {
    $fake = new FakeHttpClient([rateLimited(), rateLimited(), rateLimited()]);
    $client = new TypesenseHttpClient($fake, ['max_retries' => 2], fn () => null);

    expect($client->sendRequest(new Request('GET', 'http://localhost/x'))->getStatusCode())->toBe(429);
    expect($fake->requests)->toHaveCount(3);
});

test('a wait longer than max_wait_seconds is not slept', function () {
    $fake = new FakeHttpClient([rateLimited(['Retry-After' => '60'])]);
    $client = new TypesenseHttpClient($fake, ['max_wait_seconds' => 5], fn () => throw new \LogicException('slept'));

    expect($client->sendRequest(new Request('GET', 'http://localhost/x'))->getStatusCode())->toBe(429);
    expect($fake->requests)->toHaveCount(1);
});

test('retrying can be turned off', function () {
    $fake = new FakeHttpClient([rateLimited()]);
    $client = new TypesenseHttpClient($fake, ['retry' => 'false'], fn () => throw new \LogicException('slept'));

    expect($client->sendRequest(new Request('GET', 'http://localhost/x'))->getStatusCode())->toBe(429);
});

test('the typesense client succeeds after a rate-limited attempt', function () {
    $fake = new FakeHttpClient([rateLimited(['Retry-After' => '0']), ok('{"collections":[]}')]);
    $client = new Client([
        'api_key' => 'xyz',
        'nodes' => [['host' => 'localhost', 'port' => '8108', 'protocol' => 'http']],
        'client' => new TypesenseHttpClient($fake, [], fn () => null),
    ]);

    expect($client->getHealth()->retrieve())->toBe(['collections' => []]);
});

test('an exhausted 429 surfaces as a typesense client error', function () {
    $client = new Client([
        'api_key' => 'xyz',
        'nodes' => [['host' => 'localhost', 'port' => '8108', 'protocol' => 'http']],
        'client' => new TypesenseHttpClient(new FakeHttpClient([rateLimited(), rateLimited()]), ['max_retries' => 1], fn () => null),
    ]);

    $client->getHealth()->retrieve();
})->throws(TypesenseClientError::class, 'Rate limit exceeded.');

test('client settings attach the retrying http client unless one is given', function () {
    $node = [['host' => 'localhost', 'port' => '8108', 'protocol' => 'http']];
    $settings = ClientSettings::prepare(['api_key' => 'xyz', 'nodes' => $node]);
    expect($settings['client'])->toBeInstanceOf(TypesenseHttpClient::class);

    $own = new FakeHttpClient([]);
    expect(ClientSettings::prepare(['api_key' => 'xyz', 'nodes' => $node, 'client' => $own])['client'])->toBe($own);
});
