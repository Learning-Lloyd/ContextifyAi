<?php

namespace Tests\Feature;

use App\Support\ProductionDatabaseReadinessCheck;
use Mockery;
use PDO;
use PDOException;
use Tests\TestCase;

class ProductionDatabaseReadinessTest extends TestCase
{
    public function test_local_health_check_does_not_open_a_database_connection(): void
    {
        $probe = Mockery::mock(ProductionDatabaseReadinessCheck::class)
            ->makePartial()
            ->shouldAllowMockingProtectedMethods();
        $probe->shouldReceive('connectOnce')->never();
        $this->app->instance(ProductionDatabaseReadinessCheck::class, $probe);

        $this->get('/up')->assertOk();
    }

    public function test_production_health_check_runs_a_bounded_read_only_mysql_query(): void
    {
        $this->app->detectEnvironment(static fn (): string => 'production');
        config(['app.debug' => false, 'database.default' => 'mysql']);

        config(['database.connections.mysql' => [
            'driver' => 'mysql',
            'url' => 'mysql://synthetic-user:synthetic-password@synthetic-db-host:3306/synthetic-contextify',
            'options' => [],
        ]]);

        $probe = Mockery::mock(ProductionDatabaseReadinessCheck::class)
            ->makePartial()
            ->shouldAllowMockingProtectedMethods();
        $probe->shouldReceive('connectOnce')
            ->once()
            ->with(Mockery::on(static fn (array $config): bool =>
                $config['driver'] === 'mysql'
                && $config['host'] === 'synthetic-db-host'
                && $config['database'] === 'synthetic-contextify'
                && $config['username'] === 'synthetic-user'
                && $config['options'][PDO::ATTR_TIMEOUT] === 1
            ))
            ->andReturn(new PDO('sqlite::memory:'));
        $this->app->instance(ProductionDatabaseReadinessCheck::class, $probe);

        $this->get('/up')->assertOk();
    }

    public function test_production_health_check_returns_generic_failure_when_database_is_unreachable(): void
    {
        $this->app->detectEnvironment(static fn (): string => 'production');
        config(['app.debug' => false, 'database.default' => 'mysql']);

        config(['database.connections.mysql' => [
            'driver' => 'mysql',
            'url' => 'mysql://synthetic-user:synthetic-password@private-host-must-not-be-returned:3306/synthetic-contextify',
            'options' => [],
        ]]);

        $probe = Mockery::mock(ProductionDatabaseReadinessCheck::class)
            ->makePartial()
            ->shouldAllowMockingProtectedMethods();
        $probe->shouldReceive('connectOnce')
            ->once()
            ->andThrow(new PDOException('Could not connect to private-host-must-not-be-returned using synthetic-password'));
        $this->app->instance(ProductionDatabaseReadinessCheck::class, $probe);

        $response = $this->get('/up')->assertInternalServerError();
        $response->assertDontSee('private-host-must-not-be-returned');
        $response->assertDontSee('synthetic-password');
        $response->assertDontSee('Could not connect');
    }

    public function test_production_health_check_fails_closed_for_non_mysql_connections(): void
    {
        $this->app->detectEnvironment(static fn (): string => 'production');
        config([
            'app.debug' => false,
            'database.default' => 'sqlite',
            'database.connections.sqlite.driver' => 'sqlite',
        ]);

        $probe = Mockery::mock(ProductionDatabaseReadinessCheck::class)
            ->makePartial()
            ->shouldAllowMockingProtectedMethods();
        $probe->shouldReceive('connectOnce')->never();
        $this->app->instance(ProductionDatabaseReadinessCheck::class, $probe);

        $response = $this->get('/up')->assertInternalServerError();
        $response->assertDontSee('Database readiness check failed');
    }
}
