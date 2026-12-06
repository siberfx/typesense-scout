<?php

namespace Siberfx\Typesense\Tests\Unit;

use InvalidArgumentException;
use Siberfx\Typesense\Standalone\TypesenseConnectionFactory;
use Siberfx\Typesense\Support\ClientSettings;
use Typesense\Client;
use Typesense\Exceptions\ConfigError;

function keyFile(string $contents): string
{
    $path = tempnam(sys_get_temp_dir(), 'tskey');
    file_put_contents($path, $contents);

    return $path;
}

function baseSettings(array $overrides = []): array
{
    return array_merge([
        'api_key' => null,
        'nodes' => [['host' => 'localhost', 'port' => '8108', 'protocol' => 'http']],
    ], $overrides);
}

test('reads the api key from api_key_file and trims the trailing newline', function () {
    $file = keyFile("secret-from-file\n");

    $settings = ClientSettings::prepare(baseSettings(['api_key_file' => $file]));

    expect($settings['api_key'])->toBe('secret-from-file');
    expect($settings)->not->toHaveKey('api_key_file');

    unlink($file);
});

test('api_key wins over api_key_file', function () {
    $settings = ClientSettings::prepare(baseSettings(['api_key' => 'inline', 'api_key_file' => '/does/not/exist']));

    expect($settings['api_key'])->toBe('inline');
});

test('a missing api_key_file is reported', function () {
    ClientSettings::prepare(baseSettings(['api_key_file' => '/does/not/exist/key']));
})->throws(InvalidArgumentException::class, 'does not exist or is not readable');

test('an empty api_key_file is reported', function () {
    $file = keyFile("  \n");

    try {
        ClientSettings::prepare(baseSettings(['api_key_file' => $file]));
    } finally {
        unlink($file);
    }
})->throws(InvalidArgumentException::class, 'is empty');

test('the standalone factory builds a client from api_key_file alone', function () {
    $file = keyFile('secret-from-file');

    expect((new TypesenseConnectionFactory)->make(baseSettings(['api_key_file' => $file])))
        ->toBeInstanceOf(Client::class);

    unlink($file);
});

test('valid settings have no problems', function () {
    expect(ClientSettings::problems(baseSettings([
        'api_key' => 'xyz',
        'connection_timeout_seconds' => '2',
        'num_retries' => 0,
        'retry_interval_seconds' => 0.5,
    ])))->toBe([]);
});

test('a missing api key is reported with the env names', function () {
    ClientSettings::prepare(baseSettings());
})->throws(ConfigError::class, 'TYPESENSE_API_KEY_FILE');

test('invalid nodes and timeouts are each reported', function () {
    $problems = ClientSettings::problems([
        'api_key' => 'xyz',
        'nodes' => [['host' => '', 'port' => '99999', 'protocol' => 'ftp']],
        'nearest_node' => ['host' => 'near', 'port' => 'abc', 'protocol' => 'https'],
        'connection_timeout_seconds' => 0,
        'num_retries' => -1,
    ]);

    expect($problems)->toBe([
        'nodes.0.host is empty.',
        'nodes.0.port must be between 1 and 65535, got [99999].',
        'nodes.0.protocol must be http or https, got [ftp].',
        'nearest_node.port must be between 1 and 65535, got [abc].',
        'connection_timeout_seconds must be a positive number, got [0].',
        'num_retries must be a non-negative number, got [-1].',
    ]);
});

test('no nodes is reported', function () {
    expect(ClientSettings::problems(['api_key' => 'xyz', 'nodes' => []]))
        ->toBe(['No nodes are configured (TYPESENSE_HOST).']);
});

test('the http client applies the configured timeouts', function () {
    $settings = ClientSettings::prepare(baseSettings([
        'api_key' => 'xyz',
        'connection_timeout_seconds' => 3,
        'request_timeout_seconds' => 15,
    ]));

    $guzzle = (new \ReflectionProperty($settings['client'], 'inner'))->getValue($settings['client']);

    expect($guzzle->getConfig('connect_timeout'))->toBe(3.0);
    expect($guzzle->getConfig('timeout'))->toBe(15.0);
});

test('timeouts fall back to defaults so requests never hang', function () {
    expect(ClientSettings::timeouts([]))->toBe([
        ClientSettings::DEFAULT_CONNECT_TIMEOUT,
        ClientSettings::DEFAULT_REQUEST_TIMEOUT,
    ]);
});

test('a non-positive request timeout is reported', function () {
    expect(ClientSettings::problems(baseSettings(['api_key' => 'xyz', 'request_timeout_seconds' => 0])))
        ->toBe(['request_timeout_seconds must be a positive number, got [0].']);
});
