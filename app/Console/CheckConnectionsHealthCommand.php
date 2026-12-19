<?php

declare(strict_types=1);

namespace Laraplate\SAO\Console;

use Illuminate\Console\Command;
use Laraplate\SAO\Models\Connection;
use Laraplate\SAO\Services\ConnectionHealthService;

/**
 * Probes one or all SAO connections against their external systems and records
 * the result. The only non-test path that performs a live health check.
 */
final class CheckConnectionsHealthCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'sao:connection:health {name? : The connection name to check; omit to check them all}';

    /**
     * @var string
     */
    protected $description = 'Probe SAO connections and record their health state <fg=bright-red>(🎫 Laraplate\SAO)</fg=bright-red>';

    #[Override]
    public function handle(ConnectionHealthService $service): int
    {
        $query = Connection::query();

        $name = $this->argument('name');

        if (is_string($name) && $name !== '') {
            $query->where('name', $name);
        }

        $connections = $query->get();

        if ($connections->isEmpty()) {
            $this->warn(is_string($name) && $name !== ''
                ? "No connection named [{$name}]."
                : 'No connections configured.');

            return self::FAILURE;
        }

        $rows = [];
        $allHealthy = true;

        foreach ($connections as $connection) {
            $result = $service->check($connection);
            $allHealthy = $allHealthy && $result->healthy;

            $rows[] = [
                $connection->name,
                $connection->driver_key,
                $result->healthy ? 'healthy' : 'unhealthy',
                $result->detail ?? '',
            ];
        }

        $this->table(['Connection', 'Driver', 'Health', 'Detail'], $rows);

        return $allHealthy ? self::SUCCESS : self::FAILURE;
    }
}
