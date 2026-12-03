<?php

declare(strict_types=1);

use ChurchCRM\Service\LocaleService;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$locales = json_decode((string) file_get_contents(APP_ROOT . '/locale/locales.json'), true);

Assert::true(LocaleService::isRightToLeft('ar_EG', $locales), 'Arabic is right to left');
Assert::true(LocaleService::isRightToLeft('he_IL', $locales), 'Hebrew is right to left');
Assert::false(LocaleService::isRightToLeft('en_US', $locales), 'English is left to right');
Assert::false(LocaleService::isRightToLeft('de_DE', $locales), 'German is left to right');
Assert::false(LocaleService::isRightToLeft('xx_XX', $locales), 'an unknown locale is left to right');
Assert::false(LocaleService::isRightToLeft('', $locales), 'an empty locale is left to right');
Assert::false(LocaleService::isRightToLeft('ar_EG', []), 'no locale metadata means left to right');
