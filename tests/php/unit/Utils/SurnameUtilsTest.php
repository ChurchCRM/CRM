<?php

declare(strict_types=1);

use ChurchCRM\Utils\SurnameUtils;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

Assert::same('Ивановы', SurnameUtils::familyName('Иванов'), '-ов takes -ы');
Assert::same('Ивановы', SurnameUtils::familyName('Иванова'), 'the feminine form gives the same family name');
Assert::same('Ивановы', SurnameUtils::familyName('Ивановы'), 'an already plural name is kept');
Assert::same('Кокшаровы', SurnameUtils::familyName('Кокшаров'), '-ов takes -ы');
Assert::same('Соловьёвы', SurnameUtils::familyName('Соловьёв'), 'ё is kept');
Assert::same('Пушкины', SurnameUtils::familyName('Пушкин'), '-ин takes -ы');
Assert::same('Толстые', SurnameUtils::familyName('Толстой'), 'adjectival -ой takes -ые');
Assert::same('Толстые', SurnameUtils::familyName('Толстая'), 'the feminine adjectival takes -ые');
Assert::same('Достоевские', SurnameUtils::familyName('Достоевский'), '-ский takes -ские');
Assert::same('Кимы', SurnameUtils::familyName('Ким'), 'a hard consonant takes -ы');
Assert::same('Паки', SurnameUtils::familyName('Пак'), 'a consonant after к takes -и');
Assert::same('Гоголи', SurnameUtils::familyName('Гоголь'), 'a soft sign takes -и');
Assert::same('Сковороды', SurnameUtils::familyName('Сковорода'), '-а takes -ы');
Assert::same('Шевченко', SurnameUtils::familyName('Шевченко'), '-ко stays indeclinable');
Assert::same('Черных', SurnameUtils::familyName('Черных'), '-ых stays indeclinable');
Assert::same('Айвазяны', SurnameUtils::familyName('Айвазян'), 'an Armenian -ян takes -ы');
Assert::same('Петровы-Водкины', SurnameUtils::familyName('Петров-Водкин'), 'both halves of a double surname');
Assert::same('ИВАНОВЫ', SurnameUtils::familyName('ИВАНОВ'), 'the case of the input is kept');
Assert::same('Ивановы', SurnameUtils::familyName('  Иванов  '), 'surrounding spaces are trimmed');
Assert::same('Smith', SurnameUtils::familyName('Smith'), 'non-Cyrillic input is untouched');
Assert::same('', SurnameUtils::familyName(''), 'an empty surname stays empty');
