<?php

declare(strict_types=1);

use ChurchCRM\data\Countries;
use ChurchCRM\data\Country;
use ChurchCRM\dto\LocaleInfo;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\LocaleService;
use ChurchCRM\Utils\DateTimeUtils;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

SystemURLs::init('', [], APP_ROOT);
SystemConfig::init();

$data = json_decode(file_get_contents(APP_ROOT . '/ChurchCRM/data/countries.json'), true, 512, JSON_THROW_ON_ERROR);
Assert::same(array_keys($data), array_keys(Countries::getAll()), 'every countries.json entry loads, in file order');

foreach ($data as $code => $entry) {
    Assert::match('#^[A-Z]{2}$#', $code, "{$code}: ISO 3166-1 alpha-2 key");
    Assert::type('string', $entry['name'], "{$code}: name");
    Assert::same([], array_diff(array_keys($entry), ['name', 'holidayName', 'dialingCode', 'trunkPrefix', 'formats']), "{$code}: known fields only");
    if (isset($entry['dialingCode'])) {
        Assert::match('#^[1-9]\d{0,2}$#', $entry['dialingCode'], "{$code}: dialing code of one to three digits");
        Assert::type('string', $entry['trunkPrefix'] ?? null, "{$code}: a dialing code comes with its trunk prefix");
    }
    if (isset($entry['trunkPrefix'])) {
        Assert::match('#^\d{0,2}$#', $entry['trunkPrefix'], "{$code}: trunk prefix");
    }

    $formats = $entry['formats'] ?? [];
    Assert::same([], array_diff(array_keys($formats), array_keys(Country::FORMAT_SETTINGS)), "{$code}: known format keys only");
    foreach (['dateFormatLong', 'dateTimeFormat', 'datePickerFormat'] as $key) {
        if (isset($formats[$key])) {
            Assert::true(DateTimeUtils::isCompleteDateFormat($formats[$key]), "{$code}: {$key} names a day, month and year");
        }
    }
    if (isset($formats['currencySymbol'])) {
        Assert::true(mb_strlen($formats['currencySymbol']) <= 8, "{$code}: currency symbol fits the setting");
    }
    if (isset($formats['currencyPosition'])) {
        Assert::contains($formats['currencyPosition'], ['before', 'after'], "{$code}: currency position");
    }
    if (isset($formats['thousandsSeparator']) || isset($formats['decimalSeparator'])) {
        Assert::same(1, mb_strlen($formats['thousandsSeparator']), "{$code}: one-character thousands separator");
        Assert::same(1, mb_strlen($formats['decimalSeparator']), "{$code}: one-character decimal separator");
        Assert::notSame($formats['thousandsSeparator'], $formats['decimalSeparator'], "{$code}: separators differ");
    }
    if (isset($formats['distanceUnit'])) {
        Assert::contains($formats['distanceUnit'], ['miles', 'kilometers'], "{$code}: distance unit");
    }
    if (isset($formats['timeZone'])) {
        Assert::contains($formats['timeZone'], Countries::getCountry($code)->getTimeZones(), "{$code}: time zone is one of the country's");
    }
    if (array_key_exists('forceUppercaseZip', $formats)) {
        Assert::type('bool', $formats['forceUppercaseZip'], "{$code}: uppercase postal codes");
    }
}

$us = Countries::getCountry('US');
Assert::same('1', $us->getDialingCode());
Assert::same('1', $us->getTrunkPrefix());
foreach ($us->getFormatSettings() as $setting => $value) {
    Assert::same(SystemConfig::getConfigItem($setting)->getDefault(), $value, "US {$setting} is today's default");
}

$norway = Countries::getCountry('NO');
Assert::same('47', $norway->getDialingCode());
Assert::same('', $norway->getTrunkPrefix(), 'Norway has no trunk prefix');
Assert::same(['Europe/Oslo'], $norway->getTimeZones());
Assert::same('d.m.Y', $norway->getFormatSettings()['sDateFormatLong']);
Assert::same('0', $norway->getFormatSettings()['bForceUppercaseZip']);

Assert::same('8', Countries::getCountry('RU')->getTrunkPrefix());
Assert::same('1', Countries::getCountry('GB')->getFormatSettings()['bForceUppercaseZip']);
Assert::true(count(Countries::getCountry('MX')->getTimeZones()) > 1, 'Mexico has several time zones');
Assert::false(isset(Countries::getCountry('MX')->getFormatSettings()['sTimeZone']), 'a country with several time zones names none');

$noData = Countries::getCountry('AQ');
Assert::null($noData->getDialingCode(), 'a country without data has no dialing code');
Assert::null($noData->getTrunkPrefix());
Assert::same([], $noData->getFormats());
Assert::same([], $noData->getFormatSettings(), 'a country without data changes no setting');

$partial = Country::fromArray('ZZ', ['name' => 'Nowhere', 'formats' => ['distanceUnit' => 'kilometers', 'unknownKey' => 'x']]);
Assert::same(['sDistanceUnit' => 'kilometers'], $partial->getFormatSettings(), 'unknown format keys are ignored');
Assert::same([], $partial->getTimeZones(), 'an unknown country code has no time zones');

foreach (LocaleService::getSupportedLocales() as $name => $config) {
    $country = (new LocaleInfo($config['locale'], null))->getCountry();
    Assert::notNull($country, "{$name}: countryCode {$config['countryCode']} resolves to a country");
    Assert::same($config['countryCode'], $country->getCountryCode(), "{$name}: LocaleInfo returns its own country");
}
