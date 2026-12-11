<?php

namespace Tests\Unit;

use App\Support\ProductionDatabaseConfiguration;
use LogicException;
use Tests\TestCase;

class ProductionDatabaseConfigurationTest extends TestCase
{
    public function test_production_rejects_missing_connection_and_sqlite_fallback(): void
    {
        foreach ([null, 'sqlite'] as $connection) {
            try {
                ProductionDatabaseConfiguration::assertValid('production', $connection, []);
                $this->fail('An unsafe production connection was accepted.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('DB_CONNECTION=mysql', $exception->getMessage());
            }
        }
    }

    public function test_production_rejects_incomplete_explicit_mysql_configuration(): void
    {
        $this->expectException(LogicException::class);

        ProductionDatabaseConfiguration::assertValid(
            'production',
            'mysql',
            ['host' => '127.0.0.1', 'database' => 'laravel', 'username' => 'root', 'port' => '3306'],
            ['host_explicit' => false, 'database_explicit' => false, 'username_explicit' => false],
        );
    }

    public function test_production_accepts_valid_ethiodeploy_mysql_url_without_exposing_credentials(): void
    {
        ProductionDatabaseConfiguration::assertValid(
            'production',
            'mysql',
            ['driver' => 'mysql', 'url' => 'mysql://contextify_user:synthetic-secret@db.example.test:3306/contextify'],
        );

        $this->assertTrue(true);
    }

    public function test_production_accepts_complete_explicit_mysql_settings(): void
    {
        ProductionDatabaseConfiguration::assertValid(
            'production',
            'mysql',
            ['driver' => 'mysql', 'host' => 'db.example.test', 'database' => 'contextify', 'username' => 'contextify_user', 'port' => '3306'],
            ['host_explicit' => true, 'database_explicit' => true, 'username_explicit' => true],
        );

        $this->assertTrue(true);
    }

    public function test_production_rejects_malformed_or_non_mysql_urls(): void
    {
        foreach (['not-a-database-url', 'pgsql://user:pass@db.example.test/contextify', 'mysql://user@db.example.test/'] as $url) {
            try {
                ProductionDatabaseConfiguration::assertValid('production', 'mysql', ['url' => $url]);
                $this->fail('An invalid or unsupported production database URL was accepted.');
            } catch (LogicException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_invalid_ports_are_rejected_and_database_credentials_are_not_in_errors(): void
    {
        try {
            ProductionDatabaseConfiguration::assertValid(
                'production',
                'mysql',
                ['driver' => 'mysql', 'host' => 'db.example.test', 'database' => 'contextify', 'username' => 'user', 'port' => '70000'],
                ['host_explicit' => true, 'database_explicit' => true, 'username_explicit' => true],
            );
            $this->fail('An invalid MySQL port was accepted.');
        } catch (LogicException $exception) {
            $this->assertSame('Production MySQL port is invalid.', $exception->getMessage());
        }

        $syntheticSecret = 'phase821-secret-marker';
        try {
            ProductionDatabaseConfiguration::assertValid(
                'production',
                'mysql',
                ['url' => "mysql://user:{$syntheticSecret}@db.example.test/"],
            );
            $this->fail('An incomplete MySQL URL was accepted.');
        } catch (LogicException $exception) {
            $this->assertStringNotContainsString($syntheticSecret, $exception->getMessage());
        }
    }

    public function test_conflicting_database_urls_are_rejected_instead_of_silently_selecting_an_override(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('conflicting DB_URL and DATABASE_URL');

        ProductionDatabaseConfiguration::assertValid(
            'production',
            'mysql',
            ['driver' => 'mysql', 'url' => 'mysql://override_user:synthetic-secret@override.example.test:3306/override_db'],
            ['urls_conflict' => true],
        );
    }

    public function test_local_and_testing_sqlite_configurations_remain_supported(): void
    {
        ProductionDatabaseConfiguration::assertValid('local', 'sqlite', []);
        ProductionDatabaseConfiguration::assertValid('testing', 'sqlite', []);

        $this->assertTrue(true);
    }
}
