<?php

namespace Siberfx\Typesense\Tests\Unit;

use InvalidArgumentException;
use Siberfx\Typesense\Standalone\TypesenseConnectionFactory;
use Siberfx\Typesense\Support\ClientSettings;
use Typesense\Client;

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

    expect((new TypesenseConnectionFactory())->make(baseSettings(['api_key_file' => $file])))
        ->toBeInstanceOf(Client::class);

    unlink($file);
});
