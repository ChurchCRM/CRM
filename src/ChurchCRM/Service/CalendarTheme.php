<?php

namespace ChurchCRM\Service;

/**
 * FullCalendar v7 theme and palette catalog. Maps each theme to its valid
 * built-in palettes and resolves the two CSS files to load so unrelated
 * palettes never collide on the same page.
 */
final class CalendarTheme
{
    public const DEFAULT_THEME = 'forma';
    public const DEFAULT_COLOR = 'blue';

    /** @var array<string, list<string>> */
    public const PALETTES = [
        'forma'   => ['blue', 'green', 'purple', 'red'],
        'breezy'  => ['amber', 'emerald', 'indigo', 'rose'],
        'monarch' => ['blue', 'green', 'purple', 'red', 'yellow'],
        'pulse'   => ['blue', 'green', 'purple', 'red'],
        'classic' => [],
    ];

    /**
     * All unique colour options for the Admin Settings select list.
     *
     * @return array{Choices: list<string>}
     */
    public static function colorChoices(): array
    {
        return [
            'Choices' => [
                gettext('Blue') . ':blue',
                gettext('Green') . ':green',
                gettext('Purple') . ':purple',
                gettext('Red') . ':red',
                gettext('Yellow') . ':yellow',
                gettext('Amber') . ':amber',
                gettext('Emerald') . ':emerald',
                gettext('Indigo') . ':indigo',
                gettext('Rose') . ':rose',
            ],
        ];
    }

    /**
     * Resolve a theme and colour into valid values plus their public stylesheet paths.
     *
     * @return array{theme: string, color: string, themeCss: string, paletteCss: string}
     */
    public static function resolve(?string $theme, ?string $color): array
    {
        $resolvedTheme = is_string($theme) && isset(self::PALETTES[$theme]) ? $theme : self::DEFAULT_THEME;
        $validColors = self::PALETTES[$resolvedTheme];

        if ($validColors === []) {
            return [
                'theme' => $resolvedTheme,
                'color' => '',
                'themeCss' => '/skin/v2/fc-themes/' . $resolvedTheme . '/theme.css',
                'paletteCss' => '/skin/v2/fc-themes/' . $resolvedTheme . '/palette.css',
            ];
        }

        $resolvedColor = is_string($color) && in_array($color, $validColors, true) ? $color : $validColors[0];

        return [
            'theme' => $resolvedTheme,
            'color' => $resolvedColor,
            'themeCss' => '/skin/v2/fc-themes/' . $resolvedTheme . '/theme.css',
            'paletteCss' => '/skin/v2/fc-themes/' . $resolvedTheme . '/palettes/' . $resolvedColor . '.css',
        ];
    }
}
