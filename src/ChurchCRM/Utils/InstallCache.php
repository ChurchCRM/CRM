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
    private const string GUARD = "<?php __halt_compiler();\n";

    /**
     * @param string       $source         what the value was fetched from; a different source is a miss
     * @param list<string> $allowedClasses classes the value may contain
     *
     * @return array<mixed>|null null when missing or expired unless expired entries are allowed
     */
    public static function get(string $name, string $source = '', array $allowedClasses = [], bool $allowExpired = false): ?array
    {
        $file = self::path($name);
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
     * @param array<mixed> $value
     */
    public static function put(string $name, array $value, int $ttl, string $source = ''): void
    {
        $file = self::path($name);
        if (!is_dir(dirname($file))) {
            @mkdir(dirname($file), 0o775, true);
        }

        // Write then rename so readers never see a partial entry; tempnam() creates it 0600.
        $temp = @tempnam(dirname($file), 'tmp');
        if ($temp === false) {
            return;
        }

        $entry = ['source' => hash('sha256', $source), 'expires' => time() + $ttl, 'value' => $value];
        if (@file_put_contents($temp, self::GUARD . serialize($entry)) === false || !@rename($temp, $file)) {
            @unlink($temp);
            LoggerUtils::getAppLogger()->warning('Could not write shared cache entry', ['name' => $name]);
        }
    }

    public static function forget(string $name): void
    {
        $file = self::path($name);
        if (is_file($file)) {
            @unlink($file);
        }
    }

    private static function path(string $name): string
    {
        return rtrim(SystemURLs::getDocumentRoot(), '/\\') . '/Include/cache/' . $name . '.php';
    }
}
