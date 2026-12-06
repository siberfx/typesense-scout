<?php

namespace Siberfx\Typesense;

use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\ServiceProvider;
use Laravel\Scout\Builder;
use Laravel\Scout\EngineManager;
use Siberfx\Typesense\Classes\CollectionIndexCache;
use Siberfx\Typesense\Console\CheckCommand;
use Siberfx\Typesense\Engines\TypesenseEngine;
use Siberfx\Typesense\Mixin\BuilderMixin;
use Siberfx\Typesense\Standalone\TypesenseManager;
use Siberfx\Typesense\Support\ClientSettings;
use Siberfx\Typesense\Support\SearchAuditor;
use Typesense\Client;

/**
 * Class TypesenseServiceProvider.
 *
 * @date    4/5/20
 *
 * @author  Selim Görmüş <info@siberfx.com>
 */
class TypesenseServiceProvider extends ServiceProvider
{
    /**
     * @throws \ReflectionException
     * @throws BindingResolutionException
     */
    public function boot(): void
    {
        // The engine shares the Typesense singleton (and so its client and
        // collection cache) with the Typesense facade.
        $this->app[EngineManager::class]->extend('typesense', static function ($app) {
            return new TypesenseEngine(
                $app->make(Typesense::class),
                Config::get('scout.typesense', []),
                SearchAuditor::fromConfig((array) Config::get('typesense.audit', [])),
            );
        });

        $this->registerMacros();

        if ($this->app->runningInConsole()) {
            $this->commands([CheckCommand::class]);

            $this->publishes([
                __DIR__.'/../config/typesense.php' => $this->app->configPath('typesense.php'),
            ], 'typesense-config');
        }
    }

    /**
     * Register singletons and aliases.
     */
    public function register(): void
    {
        $this->app->singleton(Typesense::class, static function () {
            $settings = ClientSettings::prepare(
                Config::get('scout.typesense.client-settings', []),
                Config::get('typesense', []),
            );

            $ttl = Config::get('typesense.collection_cache_ttl');

            return new Typesense(
                new Client($settings),
                $settings['api_key'],
                new CollectionIndexCache(is_numeric($ttl) && $ttl > 0 ? (float) $ttl : null),
            );
        });

        $this->app->alias(Typesense::class, 'typesense');

        $this->mergeConfigFrom(__DIR__.'/../config/typesense.php', 'typesense');

        $this->app->singleton('typesense.manager', static function ($app) {
            return TypesenseManager::fromConfig(
                $app['config']->get('typesense', []),
                $app['config']->get('scout.typesense.client-settings', []),
            );
        });

        $this->app->alias('typesense.manager', TypesenseManager::class);
    }

    /**
     * @throws \ReflectionException
     * @throws BindingResolutionException
     */
    private function registerMacros(): void
    {
        Builder::mixin($this->app->make(BuilderMixin::class));
    }
}
