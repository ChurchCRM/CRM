<?php

namespace ChurchCRM\Service;

use ChurchCRM\Config\ConfigLoader;
use ChurchCRM\Utils\VersionUtils;
use PDO;
use Throwable;

/**
 * Read-only readiness check behind GET /api/public/health.
 *
 * It answers before the application bootstraps, because the bootstrap upgrades an
 * out-of-date database and starts a session. The check only reads: it never writes,
 * never upgrades, and never starts a session.
 *
 * "ok" means the config is readable, the database answers, and the schema version
 * equals the software version. "install" (no tables yet) and "upgrade" (a schema older
 * than the software) are not faults: page requests install or upgrade the schema, and
 * the Docker stack starts its scheduler only once the web service is healthy. Anything
 * else names the first check that failed; "schema" covers a missing version row and a
 * schema newer than the software.
 */
final class HealthCheckService
{
    public const OK = 'ok';
    public const INSTALL = 'install';
    public const UPGRADE = 'upgrade';
    public const CONFIG = 'config';
    public const DATABASE = 'database';
    public const SCHEMA = 'schema';

    private const CONNECT_TIMEOUT_SECONDS = 3;

    /**
     * @param callable(string, string, string, string, string): PDO|null $connect Opens the database; defaults to a MySQL PDO connection.
     * @param string|null $softwareVersion The version of the code; defaults to the installed version.
     */
    public static function check(string $configPath, ?callable $connect = null, ?string $softwareVersion = null): string
    {
        try {
            $config = ConfigLoader::loadFromConfigPhp($configPath);
        } catch (Throwable) {
            return self::CONFIG;
        }

        try {
            $connect ??= self::connectMysql(...);
            $pdo = $connect(
                $config->getDbServerName(),
                (string) $config->getDbServerPort(),
                $config->getDbName(),
                $config->getDbUser(),
                $config->getDbPassword()
            );
            $pdo->query('SELECT 1');
        } catch (Throwable) {
            return self::DATABASE;
        }

        try {
            if ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) === []) {
                return self::INSTALL;
            }

            $row = $pdo->query('SELECT ver_version FROM version_ver ORDER BY ver_id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
            $databaseVersion = is_array($row) ? (string) ($row['ver_version'] ?? '') : '';
            $softwareVersion ??= VersionUtils::getInstalledVersion();
        } catch (Throwable) {
            return self::SCHEMA;
        }

        if ($databaseVersion === '') {
            return self::SCHEMA;
        }

        $comparison = version_compare($softwareVersion, $databaseVersion);
        if ($comparison > 0) {
            return self::UPGRADE;
        }

        return $comparison === 0 ? self::OK : self::SCHEMA;
    }

    /** 200 when ready or waiting for an install or upgrade, 503 otherwise. */
    public static function httpStatus(string $status): int
    {
        return in_array($status, [self::OK, self::INSTALL, self::UPGRADE], true) ? 200 : 503;
    }

    /** Run the check and send the answer. */
    public static function respond(string $configPath): void
    {
        $status = self::check($configPath);

        http_response_code(self::httpStatus($status));
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        echo json_encode(['status' => $status]);
    }

    private static function connectMysql(string $host, string $port, string $database, string $user, string $password): PDO
    {
        return new PDO(
            "mysql:host=$host;port=$port;dbname=$database;charset=utf8mb4",
            $user,
            $password,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => self::CONNECT_TIMEOUT_SECONDS,
            ]
        );
    }
}
