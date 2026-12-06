<?php

namespace Siberfx\Typesense\Tests\Unit;

use GuzzleHttp\Psr7\Response;
use JsonException;
use Siberfx\Typesense\Standalone\TypesenseConnection;
use Siberfx\Typesense\Support\ClientSettings;
use Siberfx\Typesense\Tests\Support\FakeHttpClient;
use Typesense\Client;
use Typesense\Exceptions\RequestUnauthorized;
use Typesense\Exceptions\ServerError;
use Typesense\Exceptions\ServiceUnavailable;

/**
 * How server and transport errors surface through the package's HTTP client.
 */
function connectionReturning(Response ...$responses): array
{
    $fake = new FakeHttpClient($responses);
    $settings = ClientSettings::prepare([
        'api_key' => 'xyz',
        'nodes' => [['host' => 'localhost', 'port' => '8108', 'protocol' => 'http']],
        'num_retries' => 1,
        'retry_interval_seconds' => 0,
        'client' => $fake,
    ]);

    return [new TypesenseConnection(new Client($settings)), $fake];
}

test('an invalid api key surfaces as RequestUnauthorized without retrying', function () {
    [$connection, $fake] = connectionReturning(new Response(401, [], '{"message":"Forbidden - a valid `x-typesense-api-key` header must be sent."}'));

    expect(fn () => $connection->listCollections())->toThrow(RequestUnauthorized::class, 'x-typesense-api-key');
    expect($fake->requests)->toHaveCount(1);
});

test('a 500 surfaces as ServerError with the server message', function () {
    [$connection] = connectionReturning(new Response(500, [], '{"message":"Internal error."}'));

    expect(fn () => $connection->search('books', ['q' => '*']))->toThrow(ServerError::class, 'Internal error.');
});

test('a 503 surfaces as ServiceUnavailable', function () {
    [$connection] = connectionReturning(new Response(503, [], '{"message":"Not Ready or Lagging"}'));

    expect(fn () => $connection->listCollections())->toThrow(ServiceUnavailable::class, 'Not Ready or Lagging');
});

test('an error body that is not json still surfaces its text', function () {
    [$connection] = connectionReturning(new Response(500, [], '<html>Bad Gateway</html>'));

    expect(fn () => $connection->listCollections())->toThrow(ServerError::class, 'Bad Gateway');
});

test('a malformed success body raises a json error instead of returning garbage', function () {
    // The Typesense client retries a body it cannot parse (num_retries = 1 here).
    [$connection, $fake] = connectionReturning(new Response(200, [], '{"collections": ['), new Response(200, [], '{"collections": ['));

    expect(fn () => $connection->listCollections())->toThrow(JsonException::class);
    expect($fake->requests)->toHaveCount(2);
});
