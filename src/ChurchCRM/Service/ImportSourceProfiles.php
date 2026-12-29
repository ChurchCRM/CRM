<?php

namespace ChurchCRM\Service;

final class ImportSourceProfiles
{
    public const string GENERIC = 'spreadsheet';

    private static function profiles(): array
    {
        static $profiles;
        if ($profiles === null) {
            $profiles = [];
            foreach (glob(__DIR__ . '/import-profiles/*.json') as $file) {
                $profiles[basename($file, '.json')] = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
            }
        }

        return $profiles;
    }

    public static function options(): array
    {
        $options = [self::GENERIC => gettext('Spreadsheet or Other System')];
        foreach (self::profiles() as $id => $profile) {
            if ($id !== self::GENERIC) {
                $options[$id] = $profile['name'];
            }
        }

        return $options;
    }

    public static function resolve(mixed $source): string
    {
        return is_string($source) && isset(self::profiles()[$source]) ? $source : self::GENERIC;
    }

    public static function peopleAliases(string $source): array
    {
        $profile = self::profiles()[$source];

        return [...$profile['people'], ...$profile['family']];
    }

    public static function peopleIgnoredHeaders(string $source): array
    {
        return self::profiles()[$source]['peopleIgnoredHeaders'] ?? [];
    }

    public static function givingAliases(string $source): array
    {
        return self::profiles()[$source]['giving'];
    }

    /**
     * @param string[] $headers
     */
    public static function suggestColumns(array $headers, array $aliasesByField): array
    {
        $normalized = array_map(static fn (string $header): string => mb_strtolower(trim($header)), $headers);
        $mapping = [];
        foreach ($aliasesByField as $field => $aliases) {
            foreach ($aliases as $alias) {
                $index = array_search(mb_strtolower($alias), $normalized, true);
                if ($index !== false) {
                    $mapping[$field] = $index;
                    break;
                }
            }
        }

        return $mapping;
    }
}
