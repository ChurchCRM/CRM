<?php

declare(strict_types=1);

use ChurchCRM\Service\LocaleService;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$catalog = ['English' => ['localeCode' => 'en-US', 'locale' => 'en_US', 'languageCode' => 'en', 'countryCode' => 'US', 'nativeName' => 'English']];
$info = LocaleService::getLocaleSetupInfo($catalog);

Assert::count(1, $info['supportedLocales'], 'the supplied catalog is used instead of locales.json');
Assert::same('en_US', $info['supportedLocales'][0]['locale']);
Assert::same('en_US', LocaleService::preferredLocale('de-DE, en;q=0.5', $catalog), 'an English-only catalog resolves to English');
