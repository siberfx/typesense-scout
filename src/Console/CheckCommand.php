<?php

namespace Siberfx\Typesense\Console;

use Illuminate\Console\Command;
use Siberfx\Typesense\Standalone\TypesenseManager;
use Siberfx\Typesense\Support\HealthCheck;
use Throwable;

/**
 * Verify the Typesense configuration and connection. Exits with 1 when a
 * check fails, so it can gate a deploy or run from a monitor.
 */
class CheckCommand extends Command
{
    protected $signature = 'typesense:check
        {--connection= : Check a standalone connection (config/typesense.php) instead of the Scout client}';

    protected $description = 'Check the Typesense configuration, connection and API key';

    public function handle(): int
    {
        $config = $this->laravel['config'];
        $connection = $this->option('connection');

        try {
            $settings = is_string($connection) && $connection !== ''
                ? $this->laravel->make(TypesenseManager::class)->resolveSettingsFor($connection)
                : (array) $config->get('scout.typesense.client-settings', []);
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        unset($settings['public']);

        $production = $this->laravel->environment('production');

        $results = HealthCheck::run(
            $settings,
            (array) $config->get('typesense', []),
            is_string($connection) && $connection !== '' ? null : (array) $config->get('scout.typesense', []),
            (bool) $production,
        );

        foreach ($results as $result) {
            $line = sprintf('%-6s %-16s %s', strtoupper($result['status']), $result['check'], $result['detail']);

            match ($result['status']) {
                HealthCheck::FAIL => $this->error($line),
                HealthCheck::WARN => $this->warn($line),
                default => $this->info($line),
            };
        }

        return HealthCheck::passed($results) ? self::SUCCESS : self::FAILURE;
    }
}
