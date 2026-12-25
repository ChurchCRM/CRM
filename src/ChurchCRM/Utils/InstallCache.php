<?php

namespace ChurchCRM\Utils;

use ChurchCRM\dto\SystemURLs;

/**
 * Install-wide cache of remote data, stored under Include/cache/ and shared by
 * every session.
 */
class InstallCache
{
    // Entries can hold personal data: PHP stops here if a server ever serves the file.
    private const GUARD = "<?php __halt_compiler();\n";

    /**
     * @param string       $source         what the value was fetched from; a different source is a miss
     * @param list<string> $allowedClasses classes the value may contain
     *
     * @return array<mixed>|null null when missing or expired unless expired entries are allowed
     */
    public static function get(string $name, string $source = '', array $allowedClasses = [], bool $allowExpired = false): ?array
    {
        foreach ([self::path($name), self::fallbackPath($name)] as $file) {
            $value = self::readEntry($file, $source, $allowedClasses, $allowExpired);
            if ($value !== null) {
                return $value;
            }
        }

        return null;
    }

    /**
     * @param array<mixed> $value
     */
    public static function put(string $name, array $value, int $ttl, string $source = ''): void
    {
        $entry = ['source' => hash('sha256', $source), 'expires' => time() + $ttl, 'value' => $value];
        if (self::writeEntry(self::path($name), $entry)) {
            return;
        }

        // Fall back to an install-scoped temp directory when Include/cache/ is read-only,
        // keeping the cache shared across all sessions rather than falling back to $_SESSION.
        if (!self::writeEntry(self::fallbackPath($name), $entry)) {
            LoggerUtils::getAppLogger()->warning('Could not write shared cache entry', ['name' => $name]);
        }
    }

    public static function forget(string $name): void
    {
        foreach ([self::path($name), self::fallbackPath($name)] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }

    /**
     * @param list<string> $allowedClasses
     *
     * @return array<mixed>|null
     */
    private static function readEntry(string $file, string $source, array $allowedClasses, bool $allowExpired): ?array
    {
        $contents = is_file($file) ? @file_get_contents($file) : false;
        if ($contents === false || !str_starts_with($contents, self::GUARD)) {
            return null;
        }

        $entry = @unserialize(substr($contents, strlen(self::GUARD)), ['allowed_classes' => $allowedClasses]);
        if (
            !is_array($entry)
            || ($entry['source'] ?? null) !== hash('sha256', $source)
            || (!$allowExpired && ($entry['expires'] ?? 0) <= time())
            || !is_array($entry['value'] ?? null)
        ) {
            return null;
        }

        return $entry['value'];
    }

    /**
     * @param array{source: string, expires: int, value: array<mixed>} $entry
     */
    private static function writeEntry(string $file, array $entry): bool
    {
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0o775, true) && !is_dir($dir)) {
            return false;
        }

        // Write then rename so readers never see a partial entry; tempnam() creates it 0600.
        $temp = @tempnam($dir, 'tmp');
        if ($temp === false) {
            return false;
        }

        if (@file_put_contents($temp, self::GUARD . serialize($entry)) === false || !@rename($temp, $file)) {
            @unlink($temp);

            return false;
        }

        return true;
    }

    private static function path(string $name): string
    {
        return rtrim(SystemURLs::getDocumentRoot(), '/\\') . '/Include/cache/' . $name . '.php';
    }

    private static function fallbackPath(string $name): string
    {
        $installKey = substr(hash('sha256', rtrim(SystemURLs::getDocumentRoot(), '/\\')), 0, 12);

        return rtrim(sys_get_temp_dir(), '/\\') . '/churchcrm-cache-' . $installKey . '/' . $name . '.php';
    }
}
