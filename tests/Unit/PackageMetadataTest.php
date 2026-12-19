<?php

namespace Siberfx\Typesense\Tests\Unit;

/**
 * Guards installation requirements that the code relies on but Composer does not enforce.
 */
trait PackageMetadataTestHelpers
{
    protected function composer(): array
    {
        return json_decode(file_get_contents(__DIR__.'/../../composer.json'), true, 512, JSON_THROW_ON_ERROR);
    }
}

uses(PackageMetadataTestHelpers::class);

test('guzzle 7 and 8 are runtime requirements', function () {
    // typesense/typesense-php needs a PSR-18 client to send any request, and the package
    // builds its HTTP client (timeouts, 429 retries, logging) on Guzzle, which is
    // PSR-18 itself from 7.0, so no httplug adapter is needed.
    $require = $this->composer()['require'];

    expect($require)->toHaveKey('guzzlehttp/guzzle');
    expect($require['guzzlehttp/guzzle'])->toBe('^7.19.1|^8.8.1');
    expect($require)->not->toHaveKey('php-http/guzzle7-adapter');
});
