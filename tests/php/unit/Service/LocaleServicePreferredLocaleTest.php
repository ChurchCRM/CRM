<?php

declare(strict_types=1);

use ChurchCRM\Service\LocaleService;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$locales = json_decode((string) file_get_contents(APP_ROOT . '/locale/locales.json'), true);

$cases = [
    'fil'               => 'tl_PH',
    'fil-PH'            => 'tl_PH',
    'zh'                => 'zh_CN',
    'zh-Hans'           => 'zh_CN',
    'zh-HK'             => 'zh_TW',
    'zh-Hant'           => 'zh_TW',
    'zh-Hant-TW'        => 'zh_TW',
    'zh-Hans-HK'        => 'zh_CN',
    'zh-Hans-TW'        => 'zh_CN',
    'zh-Hant-CN'        => 'zh_TW',
    'no'                => 'nb_NO',
    'iw-IL'             => 'he_IL',
    'fil, en;q=0.8'     => 'tl_PH',
    'zh-HK, en;q=0.8'   => 'zh_TW',
    'zh-CN'             => 'zh_CN',
    'zh-TW'             => 'zh_TW',
    'pt-BR'             => 'pt_BR',
    'de-DE'             => 'de_DE',
    'es'                => 'es_ES',
    'pt'                => 'pt_PT',
    'en'                => 'en_US',
    'xx'                => null,
    ''                  => null,
];

foreach ($cases as $acceptLanguage => $expected) {
    Assert::same($expected, LocaleService::preferredLocale($acceptLanguage, $locales), $acceptLanguage);
}
