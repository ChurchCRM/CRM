<?php

declare(strict_types=1);

use ChurchCRM\Utils\SurnameUtils;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

Assert::same('Ивановы', SurnameUtils::familyName('Иванов', 'ru_RU'), '-ов takes -ы');
Assert::same('Ивановы', SurnameUtils::familyName('Иванова', 'ru_RU'), 'the feminine form gives the same family name');
Assert::same('Ивановы', SurnameUtils::familyName('Ивановы', 'ru_RU'), 'an already plural name is kept');
Assert::same('Кокшаровы', SurnameUtils::familyName('Кокшаров', 'ru_RU'), '-ов takes -ы');
Assert::same('Соловьёвы', SurnameUtils::familyName('Соловьёв', 'ru_RU'), 'ё is kept');
Assert::same('Пушкины', SurnameUtils::familyName('Пушкин', 'ru_RU'), '-ин takes -ы');
Assert::same('Толстые', SurnameUtils::familyName('Толстой', 'ru_RU'), 'adjectival -ой takes -ые');
Assert::same('Толстые', SurnameUtils::familyName('Толстая', 'ru_RU'), 'the feminine adjectival takes -ые');
Assert::same('Достоевские', SurnameUtils::familyName('Достоевский', 'ru_RU'), '-ский takes -ские');
Assert::same('Кимы', SurnameUtils::familyName('Ким', 'ru_RU'), 'a hard consonant takes -ы');
Assert::same('Паки', SurnameUtils::familyName('Пак', 'ru_RU'), 'a consonant after к takes -и');
Assert::same('Гоголи', SurnameUtils::familyName('Гоголь', 'ru_RU'), 'a soft sign takes -и');
Assert::same('Сковороды', SurnameUtils::familyName('Сковорода', 'ru_RU'), '-а takes -ы');
Assert::same('Шевченко', SurnameUtils::familyName('Шевченко', 'ru_RU'), '-ко stays indeclinable');
Assert::same('Черных', SurnameUtils::familyName('Черных', 'ru_RU'), '-ых stays indeclinable');
Assert::same('Айвазяны', SurnameUtils::familyName('Айвазян', 'ru_RU'), 'an Armenian -ян takes -ы');
Assert::same('Петровы-Водкины', SurnameUtils::familyName('Петров-Водкин', 'ru_RU'), 'both halves of a double surname');
Assert::same('ИВАНОВЫ', SurnameUtils::familyName('ИВАНОВ', 'ru_RU'), 'the case of the input is kept');
Assert::same('Ивановы', SurnameUtils::familyName('  Иванов  ', 'ru_RU'), 'surrounding spaces are trimmed');
Assert::same('Smith', SurnameUtils::familyName('Smith', 'ru_RU'), 'non-Cyrillic input is untouched');
Assert::same('', SurnameUtils::familyName('', 'ru_RU'), 'an empty surname stays empty');
Assert::same('Гончар', SurnameUtils::familyName('Гончар', 'uk_UA'), 'a Ukrainian church keeps the typed surname');
Assert::same('Бондар', SurnameUtils::familyName('Бондар', 'uk_UA'), 'no Russian plural ending is added for uk_UA');
Assert::same('Стоянов', SurnameUtils::familyName('Стоянов', 'bg_BG'), 'a Bulgarian church keeps the typed surname');
Assert::same('Иванов', SurnameUtils::familyName('Иванов', 'en_US'), 'a non-Russian church keeps the typed surname');
