<?php

declare(strict_types=1);

use ChurchCRM\dto\LocaleInfo;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\RecurrenceDateGenerator;
use Tester\Assert;
use Tester\Environment;

require dirname(__DIR__, 2) . '/bootstrap.php';

SystemURLs::init('', [], APP_ROOT);

// English ordinals and default m-d yearly formatting
Assert::same('1st', RecurrenceDateGenerator::formatDayOfMonth(1, 'en'));
Assert::same('2nd', RecurrenceDateGenerator::formatDayOfMonth(2, 'en'));
Assert::same('25th', RecurrenceDateGenerator::formatDayOfMonth(25, 'en'));

// Non-English locales omit English ordinal suffixes
Assert::same('1', RecurrenceDateGenerator::formatDayOfMonth(1, 'fr'));
Assert::same('2', RecurrenceDateGenerator::formatDayOfMonth(2, 'es'));
Assert::same('25', RecurrenceDateGenerator::formatDayOfMonth(25, 'de'));

setlocale(LC_ALL, 'C');
putenv('LANGUAGE');
Assert::same('Weekly on Sundays', RecurrenceDateGenerator::formatRecurrenceSummary('weekly', 'Sunday', null, null, 'en', 'd/m'));
Assert::same('Monthly on 1st', RecurrenceDateGenerator::formatRecurrenceSummary('monthly', null, 1, null, 'en', 'd/m'));
Assert::same('Yearly on 25/12', RecurrenceDateGenerator::formatRecurrenceSummary('yearly', null, null, '2000-12-25', 'en', 'd/m'));
Assert::same('None', RecurrenceDateGenerator::formatRecurrenceSummary('none', null, null, null, 'en', 'd/m'));

// Verify full-phrase gettext translation with reordered placeholders
$hasEnglish = setlocale(LC_ALL, 'en_US.UTF-8', 'en_US.utf8', 'en_GB.UTF-8', 'en_GB.utf8') !== false;
if (!$hasEnglish) {
    Environment::skip('No en_US or en_GB UTF-8 locale is installed, so the catalog cannot be read.');
}

$dir = sys_get_temp_dir() . '/recurrence-locale-' . getmypid();
$probeLocale = 'yy_PROBE';
register_shutdown_function(static function () use ($dir): void {
    foreach (glob($dir . '/*/LC_MESSAGES/*.mo') ?: [] as $file) {
        @unlink($file);
        @rmdir(dirname($file));
        @rmdir(dirname($file, 2));
    }
    @rmdir($dir);
});

writeMessagesCatalog($dir, $probeLocale, ['Hello' => 'Ola']);
rename($dir . '/' . $probeLocale . '/LC_MESSAGES/messages.mo', $dir . '/' . $probeLocale . '/LC_MESSAGES/probe.mo');
bindtextdomain('probe', $dir);
putenv('LANGUAGE=' . $probeLocale);
$honorsLanguage = dgettext('probe', 'Hello') === 'Ola';
putenv('LANGUAGE');
if (!$honorsLanguage) {
    Environment::skip('This gettext runtime ignores LANGUAGE, so the selected locale catalog cannot be read.');
}

$locale = 'es_TEST';
(new LocaleInfo($locale, null))->activate();
writeMessagesCatalog($dir, $locale, [
    'Sundays' => 'domingos',
    'Weekly on %s' => 'Cada semana los %s',
    'Monthly on %s' => 'El día %s de cada mes',
    'Yearly on %s' => 'Cada año el %s',
]);
bindtextdomain('messages', $dir);
bind_textdomain_codeset('messages', 'UTF-8');

Assert::same('Cada semana los domingos', RecurrenceDateGenerator::formatRecurrenceSummary('weekly', 'Sunday', null, null, 'es', 'd/m'));
Assert::same('El día 1 de cada mes', RecurrenceDateGenerator::formatRecurrenceSummary('monthly', null, 1, null, 'es', 'd/m'));
Assert::same('Cada año el 25/12', RecurrenceDateGenerator::formatRecurrenceSummary('yearly', null, null, '2000-12-25', 'es', 'd/m'));
