<?php

namespace ChurchCRM\Service;

use ChurchCRM\dto\SystemConfig;

/**
 * FullCalendar v7 theme and palette catalog. Maps each theme to its valid
 * built-in palettes and resolves the two CSS files to load so unrelated
 * palettes never collide on the same page.
 */
final class CalendarTheme
{
    public const string DEFAULT_THEME = 'forma';
    public const string DEFAULT_COLOR = 'blue';

    /** @var array<string, list<string>> */
    public const array PALETTES = [
        'forma'   => ['blue', 'green', 'purple', 'red'],
        'breezy'  => ['amber', 'emerald', 'indigo', 'rose'],
        'monarch' => ['blue', 'green', 'purple', 'red', 'yellow'],
        'pulse'   => ['blue', 'green', 'purple', 'red'],
        'classic' => [],
    ];

    public static function configured(?string $override = null): array
    {
        return self::resolve($override ?: SystemConfig::getValue('sCalendarTheme'), SystemConfig::getValue('sCalendarColor'));
    }

    public static function viewSettings(): array
    {
        return [
            'desktopDefaultView' => SystemConfig::getValue('sCalendarDefaultView'),
            'mobileDefaultView' => SystemConfig::getValue('sCalendarMobileDefaultView'),
            'strictMonth' => SystemConfig::getBooleanValue('bCalendarStrictMonth'),
            'strictPrint' => SystemConfig::getBooleanValue('bCalendarStrictPrint'),
        ];
    }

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

        $resolvedColor = in_array($color, $validColors, true) ? $color : ($validColors[0] ?? '');
        $base = '/skin/v2/fc-themes/' . $resolvedTheme;

        return [
            'theme' => $resolvedTheme,
            'color' => $resolvedColor,
            'themeCss' => $base . '/theme.css',
            'paletteCss' => $resolvedColor === '' ? $base . '/palette.css' : $base . '/palettes/' . $resolvedColor . '.css',
        ];
    }
}
