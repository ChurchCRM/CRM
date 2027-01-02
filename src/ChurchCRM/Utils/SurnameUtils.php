<?php

namespace ChurchCRM\Utils;

use ChurchCRM\dto\SystemConfig;

/**
 * A family takes the surname of its first member in the plural family form:
 * "Кокшаров" is listed as "Кокшаровы". Surnames Russian never declines keep
 * the form they were typed in (Шевченко, Черных, Гюго).
 *
 * The rewrite applies only in a Russian church (sLanguage ru_RU): the plural
 * endings are Russian, and «ы» is not in the Ukrainian or Bulgarian alphabet,
 * so other churches keep the surname exactly as typed. A surname typed in
 * Latin or any other non-Cyrillic script also comes back unchanged.
 */
final class SurnameUtils
{
    /** Endings that keep a surname out of the plural, whatever else matches. */
    private const INDECLINABLE_ENDINGS = ['швили', 'дзе', 'енко', 'ко', 'ых', 'их', 'аго', 'яго', 'ово', 'иа', 'уа', 'ия'];

    /** Longest ending first: 'ская' has to win over 'ая'. */
    private const PLURAL_ENDINGS = [
        'ская' => 'ские',
        'цкая' => 'цкие',
        'яя' => 'ие',
        'ая' => 'ые',
        'ский' => 'ские',
        'цкий' => 'цкие',
        'ской' => 'ские',
        'цкой' => 'цкие',
        'ый' => 'ые',
        'ий' => 'ие',
        'ой' => 'ые',
        'ова' => 'овы',
        'ева' => 'евы',
        'ёва' => 'ёвы',
        'ина' => 'ины',
        'ына' => 'ыны',
        'ов' => 'овы',
        'ев' => 'евы',
        'ёв' => 'ёвы',
        'ин' => 'ины',
        'ын' => 'ыны',
    ];

    public static function familyName(string $surname, ?string $language = null): string
    {
        $surname = trim($surname);
        if ($surname === '' || preg_match('/^[А-Яа-яЁё-]+$/u', $surname) !== 1) {
            return $surname;
        }
        if (!self::isRussianChurch($language)) {
            return $surname;
        }
        if (str_contains($surname, '-')) {
            return implode('-', array_map(
                static fn (string $part): string => self::familyName($part, $language),
                explode('-', $surname)
            ));
        }

        $lower = mb_strtolower($surname);
        if (self::endsWithAny($lower, self::INDECLINABLE_ENDINGS)) {
            return $surname;
        }
        if (self::endsWithAny($lower, array_values(self::PLURAL_ENDINGS))) {
            return $surname;
        }
        foreach (self::PLURAL_ENDINGS as $ending => $plural) {
            if (str_ends_with($lower, $ending)) {
                return self::replaceEnding($surname, mb_strlen($ending), $plural);
            }
        }

        $last = mb_substr($lower, -1);
        if ($last === 'ь' || $last === 'й' || $last === 'я') {
            return self::replaceEnding($surname, 1, 'и');
        }
        if ($last === 'а') {
            $stem = mb_substr($lower, 0, -1);

            return self::replaceEnding($surname, 1, preg_match('/[гкхжчшщц]$/u', $stem) === 1 ? 'и' : 'ы');
        }
        if (preg_match('/[бвгджзклмнпрстфхцчшщ]$/u', $last) === 1) {
            return self::replaceEnding($surname, 0, preg_match('/[гкхжчшщ]$/u', $last) === 1 ? 'и' : 'ы');
        }

        return $surname;
    }

    private static function isRussianChurch(?string $language): bool
    {
        if ($language === null) {
            try {
                $language = (string) SystemConfig::getValue('sLanguage');
            } catch (\Throwable) {
                // Config not initialised (e.g. unit tests): do not rewrite.
                return false;
            }
        }

        return $language === 'ru_RU';
    }

    private static function endsWithAny(string $haystack, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (str_ends_with($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }

    private static function replaceEnding(string $surname, int $remove, string $plural): string
    {
        $keep = mb_substr($surname, 0, mb_strlen($surname) - $remove);

        return $keep . (mb_strtolower(mb_substr($surname, -1)) === mb_substr($surname, -1) ? $plural : mb_strtoupper($plural));
    }
}
