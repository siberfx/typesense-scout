<?php

namespace Siberfx\Typesense\Tests\Unit;

use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Container\Container;
use RuntimeException;
use Siberfx\Typesense\Http\TypesenseHttpClient;
use Siberfx\Typesense\Support\ClientSettings;
use Siberfx\Typesense\Tests\Support\FakeHttpClient;
use Siberfx\Typesense\Tests\Support\MemoryLogger;

function searchRequest(): Request
{
    return new Request(
        'GET',
        'http://localhost:8108/collections/users/documents/search?q=secret+term&filter_by=tenant:1',
        ['X-TYPESENSE-API-KEY' => 'super-secret-key'],
        '{"document":"private"}',
    );
}

test('a request is logged with method path status and duration only', function () {
    $logger = new MemoryLogger();
    $client = new TypesenseHttpClient(new FakeHttpClient([new Response(200, [], '{}')]), logger: $logger);

    $client->sendRequest(searchRequest());

    expect($logger->entries)->toHaveCount(1);
    $entry = $logger->entries[0];
    expect($entry['level'])->toBe('debug');
    expect($entry['message'])->toBe('Typesense request');
    expect($entry['context'])->toMatchArray([
        'method' => 'GET',
        'path' => '/collections/users/documents/search',
        'status' => 200,
        'retries' => 0,
    ]);
    expect($entry['context'])->toHaveKey('duration_ms');

    $logged = json_encode($logger->entries);
    expect($logged)->not->toContain('super-secret-key');
    expect($logged)->not->toContain('secret+term');
    expect($logged)->not->toContain('private');
});

test('client errors log as warning and server errors as error', function () {
    $logger = new MemoryLogger();
    $client = new TypesenseHttpClient(
        new FakeHttpClient([new Response(401, [], '{}'), new Response(503, [], '{}')]),
        logger: $logger,
        logging: ['log_requests' => false],
    );

    $client->sendRequest(searchRequest());
    $client->sendRequest(searchRequest());

    expect(array_column($logger->entries, 'level'))->toBe(['warning', 'error']);
    expect($logger->entries[0]['message'])->toBe('Typesense request failed');
});

test('network errors are logged and rethrown', function () {
    $logger = new MemoryLogger();
    $client = new TypesenseHttpClient(new FakeHttpClient([]), logger: $logger);

    expect(fn () => $client->sendRequest(searchRequest()))->toThrow(RuntimeException::class);
    expect($logger->entries[0]['level'])->toBe('error');
    expect($logger->entries[0]['context']['exception'])->toContain('No response queued.');
});

test('retries are counted in the log entry', function () {
    $logger = new MemoryLogger();
    $client = new TypesenseHttpClient(
        new FakeHttpClient([new Response(429, ['Retry-After' => '0']), new Response(200)]),
        [],
        fn () => null,
        $logger,
    );

    $client->sendRequest(searchRequest());

    expect($logger->entries[0]['context']['retries'])->toBe(1);
});

test('logging resolves the configured channel from the log manager', function () {
    $channelLogger = new MemoryLogger();
    $manager = new class($channelLogger) {
        public array $asked = [];

        public function __construct(private MemoryLogger $logger)
        {
        }

        public function channel(string $name): MemoryLogger
        {
            $this->asked[] = $name;

            return $this->logger;
        }
    };

    $container = new Container();
    $container->instance('log', $manager);
    Container::setInstance($container);

    try {
        expect(ClientSettings::logger(['enabled' => true, 'channel' => 'typesense']))->toBe($channelLogger);
        expect($manager->asked)->toBe(['typesense']);
        expect(ClientSettings::logger(['enabled' => false, 'channel' => 'typesense']))->toBeNull();
    } finally {
        Container::setInstance(null);
    }
});
