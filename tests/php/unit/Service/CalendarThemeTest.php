<?php

declare(strict_types=1);

use ChurchCRM\Service\CalendarTheme;
use Tester\Assert;

require __DIR__ . '/../../bootstrap.php';

// Defaults and unknown values fall back to forma + blue.
Assert::same(
    [
        'theme' => 'forma',
        'color' => 'blue',
        'themeCss' => '/skin/v2/fc-themes/forma/theme.css',
        'paletteCss' => '/skin/v2/fc-themes/forma/palettes/blue.css',
    ],
    CalendarTheme::resolve(null, null)
);
Assert::same('forma', CalendarTheme::resolve('unknown', 'emerald')['theme']);
Assert::same('blue', CalendarTheme::resolve('unknown', 'emerald')['color']);

// Invalid colour for a valid theme falls back to that theme's first palette.
$breezyFallback = CalendarTheme::resolve('breezy', 'blue');
Assert::same('breezy', $breezyFallback['theme']);
Assert::same('amber', $breezyFallback['color']);
Assert::same('/skin/v2/fc-themes/breezy/palettes/amber.css', $breezyFallback['paletteCss']);

// Valid theme + colour combinations resolve to their exact files.
$monarchYellow = CalendarTheme::resolve('monarch', 'yellow');
Assert::same('monarch', $monarchYellow['theme']);
Assert::same('yellow', $monarchYellow['color']);
Assert::same('/skin/v2/fc-themes/monarch/theme.css', $monarchYellow['themeCss']);
Assert::same('/skin/v2/fc-themes/monarch/palettes/yellow.css', $monarchYellow['paletteCss']);

// Classic uses its single built-in palette file.
Assert::same(
    [
        'theme' => 'classic',
        'color' => '',
        'themeCss' => '/skin/v2/fc-themes/classic/theme.css',
        'paletteCss' => '/skin/v2/fc-themes/classic/palette.css',
    ],
    CalendarTheme::resolve('classic', 'red')
);
