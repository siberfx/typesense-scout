<?php

namespace Siberfx\Typesense\Tests\Unit;

use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;
use Laravel\Scout\EngineManager;
use ReflectionProperty;
use Siberfx\Typesense\Engines\TypesenseEngine;
use Siberfx\Typesense\Tests\Support\ArrayConfig;
use Siberfx\Typesense\Typesense;
use Siberfx\Typesense\TypesenseServiceProvider;

/**
 * Boots the service provider in a bare container (the package does not depend on
 * laravel/framework), with just the bindings the provider uses.
 */

class ServiceProviderTestApp extends Container
{
    public function runningInConsole(): bool
    {
        return false;
    }

    public function configPath($path = ''): string
    {
        return $path;
    }
}

trait ServiceProviderTestHelpers
{
    protected function bootedApp(): ServiceProviderTestApp
    {
        $app = new ServiceProviderTestApp();
        $app->instance('config', new ArrayConfig([
            'scout' => ['typesense' => ['client-settings' => [
                'api_key' => 'xyz',
                'nodes' => [['host' => 'localhost', 'port' => '8108', 'protocol' => 'http']],
            ]]],
        ]));
        $app->singleton(EngineManager::class, static fn ($app) => new EngineManager($app));

        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);

        $provider = new TypesenseServiceProvider($app);
        $provider->register();
        $provider->boot();

        return $app;
    }
}

uses(ServiceProviderTestHelpers::class);

afterEach(function () {
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication(null);
});

test('the scout engine shares the typesense singleton', function () {
    $app = $this->bootedApp();

    $engine = $app->make(EngineManager::class)->engine('typesense');

    expect($engine)->toBeInstanceOf(TypesenseEngine::class);
    expect((new ReflectionProperty(TypesenseEngine::class, 'typesense'))->getValue($engine))
        ->toBe($app->make(Typesense::class));
});

test('the collection cache ttl comes from typesense config', function () {
    $app = $this->bootedApp();
    $app['config']->set('typesense.collection_cache_ttl', '120');
    $app->forgetInstance(Typesense::class);

    $cache = (new ReflectionProperty(Typesense::class, 'collectionCache'))->getValue($app->make(Typesense::class));

    expect((new ReflectionProperty($cache, 'ttlSeconds'))->getValue($cache))->toBe(120.0);
});
