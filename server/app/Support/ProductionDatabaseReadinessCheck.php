<?php

namespace App\Support;

use Illuminate\Database\ConfigurationUrlParser;
use Illuminate\Database\Connectors\MySqlConnector;
use PDO;
use RuntimeException;
use Throwable;

class ProductionDatabaseReadinessCheck
{
    private const CONNECTION_TIMEOUT_SECONDS = 1;

    public function check(): void
    {
        if (! app()->environment('production')) {
            return;
        }

        $connectionName = config('database.default');
        $connection = is_string($connectionName)
            ? config('database.connections.'.$connectionName)
            : null;

        if (! is_array($connection) || ($connection['driver'] ?? null) !== 'mysql') {
            throw new RuntimeException('Database readiness check failed.');
        }

        $pdo = null;
        try {
            // Resolve DB_URL / DATABASE_URL through Laravel's own URL parser.
            $connection = (new ConfigurationUrlParser)->parseConfiguration($connection);
            if (($connection['driver'] ?? null) !== 'mysql') {
                throw new RuntimeException('Database readiness check failed.');
            }

            $connection = array_replace($connection, $connection['write'] ?? []);
            unset($connection['read'], $connection['write']);
            $connection['options'] = array_replace(
                $connection['options'] ?? [],
                [PDO::ATTR_TIMEOUT => self::CONNECTION_TIMEOUT_SECONDS],
            );

            // Laravel's standard connector retries lost connections. A single
            // direct PDO connect keeps an unavailable database within the
            // hosting platform's per-request health-check window.
            $pdo = $this->connectOnce($connection);
            $pdo->query('SELECT 1');
        } catch (Throwable) {
            // Keep connection details out of the public health response and logs.
            throw new RuntimeException('Database readiness check failed.');
        } finally {
            $pdo = null;
        }
    }

    protected function connectOnce(array $connection): PDO
    {
        return (new class extends MySqlConnector
        {
            public function connectWithoutRetry(array $connection): PDO
            {
                return new PDO(
                    $this->getDsn($connection),
                    $connection['username'] ?? null,
                    $connection['password'] ?? null,
                    $this->getOptions($connection),
                );
            }
        })->connectWithoutRetry($connection);
    }
}
