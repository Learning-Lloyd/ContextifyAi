<?php

namespace App\Support;

use Illuminate\Support\ConfigurationUrlParser;
use LogicException;
use Throwable;

final class ProductionDatabaseConfiguration
{
    /**
     * Fail before production requests or database commands can use an unsafe
     * or implicitly defaulted database connection.
     *
     * @param  array<string, mixed>  $mysql
     * @param  array<string, bool>  $explicitFields
     */
    public static function assertValid(
        string $environment,
        ?string $defaultConnection,
        array $mysql,
        array $explicitFields = [],
    ): void {
        if (strtolower($environment) !== 'production') {
            return;
        }

        if ($defaultConnection !== 'mysql') {
            throw new LogicException(
                'Production database configuration is unsafe. Set DB_CONNECTION=mysql and configure the Contextify MySQL connection.'
            );
        }

        if (! empty($explicitFields['urls_conflict'])) {
            throw new LogicException(
                'Production database configuration has conflicting DB_URL and DATABASE_URL values. Remove the unintended override or make both values identical.'
            );
        }

        $url = trim((string) ($mysql['url'] ?? ''));

        if ($url !== '') {
            self::assertValidUrl($url);

            return;
        }

        foreach (['host', 'database', 'username'] as $field) {
            if (empty($explicitFields[$field.'_explicit']) || trim((string) ($mysql[$field] ?? '')) === '') {
                throw new LogicException(
                    'Production MySQL configuration is incomplete. Configure the MySQL URL or explicitly set DB_HOST, DB_DATABASE, and DB_USERNAME.'
                );
            }
        }

        self::assertValidPort($mysql['port'] ?? null);
    }

    private static function assertValidUrl(string $url): void
    {
        try {
            $parts = parse_url($url);
            $parsed = (new ConfigurationUrlParser)->parseConfiguration(['url' => $url]);
        } catch (Throwable) {
            throw new LogicException(
                'Production MySQL URL configuration is invalid. Verify DB_URL and DATABASE_URL without sharing their values.'
            );
        }

        if ($parts === false) {
            throw new LogicException(
                'Production MySQL URL configuration is invalid. Verify DB_URL and DATABASE_URL without sharing their values.'
            );
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $database = ltrim((string) ($parts['path'] ?? ''), '/');

        if ($parts === false
            || ! in_array($scheme, ['mysql', 'mysql2'], true)
            || ($parsed['driver'] ?? null) !== 'mysql'
            || trim((string) ($parts['host'] ?? '')) === ''
            || trim((string) ($parts['user'] ?? '')) === ''
            || trim($database) === '') {
            throw new LogicException(
                'Production database URL must identify a MySQL host, database, and username. Verify DB_URL/DATABASE_URL without sharing their values.'
            );
        }

        self::assertValidPort($parts['port'] ?? ($parsed['port'] ?? null));
    }

    private static function assertValidPort(mixed $port): void
    {
        if ($port === null || $port === '') {
            return;
        }

        if (! is_numeric($port) || (int) $port < 1 || (int) $port > 65535) {
            throw new LogicException('Production MySQL port is invalid.');
        }
    }
}
