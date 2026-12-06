<?php

namespace Siberfx\Typesense\Tests\Unit;

use GuzzleHttp\Psr7\Response;
use Illuminate\Container\Container;
use Siberfx\Typesense\Console\CheckCommand;
use Siberfx\Typesense\Support\HealthCheck;
use Siberfx\Typesense\Tests\Support\ArrayConfig;
use Siberfx\Typesense\Tests\Support\FakeHttpClient;
use Symfony\Component\Console\Tester\CommandTester;

function checkSettings(array $responses, array $overrides = []): array
{
    return array_merge([
        'api_key' => 'xyz',
        'nodes' => [['host' => 'localhost', 'port' => '8108', 'protocol' => 'http']],
        'connection_timeout_seconds' => 2,
        'num_retries' => 0,
        'client' => new FakeHttpClient($responses),
    ], $overrides);
}

function statuses(array $results): array
{
    return array_combine(array_column($results, 'check'), array_column($results, 'status'));
}

test('a healthy cluster passes every check', function () {
    $results = HealthCheck::run(checkSettings([
        new Response(200, [], '{"ok":true}'),
        new Response(200, [], '[{"name":"users"}]'),
    ]), [], ['escape_filter_values' => true]);

    expect(statuses($results))->toBe([
        'Configuration' => 'pass',
        'API key source' => 'pass',
        'Timeouts' => 'pass',
        'Filter escaping' => 'pass',
        'Reachable' => 'pass',
        'API key' => 'pass',
    ]);
    expect(HealthCheck::passed($results))->toBeTrue();
});

test('a rejected api key fails', function () {
    $results = HealthCheck::run(checkSettings([
        new Response(200, [], '{"ok":true}'),
        new Response(401, [], '{"message":"Forbidden - a valid `x-typesense-api-key` header must be sent."}'),
    ]));

    expect(statuses($results)['API key'])->toBe('fail');
    expect(HealthCheck::passed($results))->toBeFalse();
});

test('an invalid configuration stops before any request', function () {
    $results = HealthCheck::run(checkSettings([], ['api_key' => null]));

    expect($results)->toHaveCount(1);
    expect($results[0]['status'])->toBe('fail');
    expect($results[0]['detail'])->toContain('No API key');
});

test('an unreachable cluster fails', function () {
    $results = HealthCheck::run(checkSettings([new Response(503, [], '{"message":"Not Ready"}')]));

    expect(statuses($results)['Reachable'])->toBe('fail');
});

test('escaping off, a missing timeout and an inline key in production are warnings', function () {
    $results = HealthCheck::run(
        checkSettings([new Response(200, [], '{"ok":true}'), new Response(200, [], '[]')], ['connection_timeout_seconds' => null]),
        [],
        ['escape_filter_values' => false],
        true,
    );

    expect(statuses($results))->toMatchArray([
        'API key source' => 'warn',
        'Timeouts' => 'warn',
        'Filter escaping' => 'warn',
    ]);
    expect(HealthCheck::passed($results))->toBeTrue();
});

test('the command exits with 1 when a check fails', function () {
    $app = new class extends Container
    {
        public function environment(...$environments): bool
        {
            return false;
        }

        public function runningUnitTests(): bool
        {
            return true;
        }
    };
    $app->instance('config', new ArrayConfig(['scout' => ['typesense' => ['client-settings' => checkSettings([], ['api_key' => null])]]]));

    $command = new CheckCommand;
    $command->setLaravel($app);
    $tester = new CommandTester($command);

    expect($tester->execute([]))->toBe(1);
    expect($tester->getDisplay())->toContain('FAIL   Configuration');
});
