<?php

namespace ChurchCRM\Service;

use ChurchCRM\Authentication\AuthenticationManager;

class DatabaseVersionService
{
    // The oldest versions their vendors still patch, kept in step with supported-databases.json by
    // scripts/ci/sync-supported-databases.js. Below them, and at or above the required versions,
    // ChurchCRM runs with a security warning.
    public const MIN_MYSQL = '8.4';
    public const MIN_MARIADB = '10.11';

    // Install and upgrade stop before any schema change when the server is older than these.
    public const REQUIRED_MYSQL = '8.0';
    public const REQUIRED_MARIADB = '10.6';

    /** Plain-language reason for a database connection failure, keyed by TelemetryService::databaseFailureReason(). */
    public static function connectionMessage(string $reason): string
    {
        return match ($reason) {
            'database_host_unreachable' => gettext('ChurchCRM could not find the database server. Check the database server address and port with your web host.'),
            'database_login_rejected' => gettext('The database user name or password is wrong. Check both with your web host; they are not your hosting sign-in.'),
            'database_not_found' => gettext('The user name and password worked, but there is no database with that name. Check the database name, or create the database first.'),
            'database_access_denied' => gettext('The user name and password worked, but that user is not allowed to use this database. Check the database name, or ask your web host to give the user access to it.'),
            default => gettext('ChurchCRM could not connect to the database. Check every field with your web host, or ask for help on Discord.'),
        };
    }

    /**
     * @return array{engine: string, version: string}|null null when the server did not report a version
     */
    public static function parse(?string $serverVersion): ?array
    {
        if ($serverVersion === null || !preg_match('/\d+\.\d+(\.\d+)?/', $serverVersion)) {
            return null;
        }

        if (stripos($serverVersion, 'mariadb') !== false) {
            // MariaDB prefixes its version with "5.5.5-" over some connections
            $serverVersion = preg_replace('/^5\.5\.5-/', '', $serverVersion);
            preg_match('/\d+\.\d+(\.\d+)?/', $serverVersion, $found);

            return ['engine' => 'MariaDB', 'version' => $found[0]];
        }

        preg_match('/\d+\.\d+(\.\d+)?/', $serverVersion, $found);

        return ['engine' => 'MySQL', 'version' => $found[0]];
    }

    /**
     * An unreadable version counts as allowed and supported: only a version we can read warns or blocks.
     *
     * supported: at or above the vendor-patched floor.
     * allowed: at or above the version install and upgrade accept.
     *
     * @return array{supported: bool, allowed: bool, engine: string, version: string}
     */
    public static function check(?string $serverVersion): array
    {
        $parsed = self::parse($serverVersion);
        if ($parsed === null) {
            return ['supported' => true, 'allowed' => true, 'engine' => '', 'version' => ''];
        }

        $mariadb = $parsed['engine'] === 'MariaDB';

        return $parsed + [
            'supported' => version_compare($parsed['version'], $mariadb ? self::MIN_MARIADB : self::MIN_MYSQL, '>='),
            'allowed' => version_compare($parsed['version'], $mariadb ? self::REQUIRED_MARIADB : self::REQUIRED_MYSQL, '>='),
        ];
    }

    /**
     * Whether the current visitor is signed in. Signed-out visitors never see the detected engine and version.
     */
    private static function visitorIsSignedIn(): bool
    {
        try {
            return AuthenticationManager::validateUserSessionIsActive(false);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * The security warning for a database its vendor no longer patches, or null when it is
     * supported or below the version install and upgrade accept.
     * The engine and version are named when $withDetails is true (default: only for signed-in visitors).
     */
    public static function getSecurityRiskMessage(?string $serverVersion = null, ?bool $withDetails = null): ?string
    {
        $result = self::check($serverVersion ?? SystemService::getDBServerVersion());
        if ($result['supported'] || !$result['allowed']) {
            return null;
        }

        $withDetails ??= self::visitorIsSignedIn();
        if (!$withDetails) {
            return sprintf(
                gettext('Your database is a security risk: its vendor no longer ships security fixes for that version. ChurchCRM keeps working, but ask your host to move to MariaDB %1$s+ or MySQL %2$s+.'),
                self::MIN_MARIADB,
                self::MIN_MYSQL
            );
        }

        return sprintf(
            gettext('Your database (%1$s %2$s) is a security risk: its vendor no longer ships security fixes for that version. ChurchCRM keeps working, but ask your host to move to MariaDB %3$s+ or MySQL %4$s+.'),
            $result['engine'],
            $result['version'],
            self::MIN_MARIADB,
            self::MIN_MYSQL
        );
    }

    /**
     * Why install and upgrade must stop, or null when the server is new enough to continue.
     * Names the minimum and the recommended version; names the detected engine and version when
     * $withDetails is true (default: only for signed-in visitors).
     */
    public static function getBlockMessage(?string $serverVersion = null, ?bool $withDetails = null): ?string
    {
        $result = self::check($serverVersion ?? SystemService::getDBServerVersion());
        if ($result['allowed']) {
            return null;
        }

        $withDetails ??= self::visitorIsSignedIn();
        $first = $withDetails
            ? sprintf(
                gettext('Your database (%1$s %2$s) is older than ChurchCRM can install or upgrade. Move it to MySQL %3$s or newer, or MariaDB %4$s or newer, first. ChurchCRM left the database unchanged.'),
                $result['engine'],
                $result['version'],
                self::REQUIRED_MYSQL,
                self::REQUIRED_MARIADB
            )
            : sprintf(
                gettext('Your database is older than ChurchCRM can install or upgrade. Move it to MySQL %1$s or newer, or MariaDB %2$s or newer, first. ChurchCRM left the database unchanged.'),
                self::REQUIRED_MYSQL,
                self::REQUIRED_MARIADB
            );

        return $first . ' ' . sprintf(
            gettext('Ask your host for MySQL %1$s+ or MariaDB %2$s+, the recommended versions.'),
            self::MIN_MYSQL,
            self::MIN_MARIADB
        );
    }
}
