<?php

declare(strict_types=1);

use ChurchCRM\dto\LocaleInfo;
use ChurchCRM\dto\SystemURLs;
use Tester\Assert;
use Tester\Environment;

require dirname(__DIR__, 2) . '/bootstrap.php';

SystemURLs::init('', [], APP_ROOT);

$hasEnglish = setlocale(LC_ALL, 'en_US.UTF-8', 'en_US.utf8', 'en_GB.UTF-8', 'en_GB.utf8') !== false;

putenv('LANGUAGE');
$posixLocale = setlocale(LC_ALL, 'POSIX');
Assert::same($posixLocale, (new LocaleInfo('POSIX', null))->activate(), 'the bare locale is used when UTF-8 variants are unavailable');
Assert::same('POSIX', getenv('LANGUAGE'));

$locale = 'xx_NOWHERE';
setlocale(LC_ALL, 'C');

Assert::false((new LocaleInfo($locale, null))->activate(), 'a missing OS locale is reported');
Assert::same($locale, getenv('LANGUAGE'), 'LANGUAGE names the selected locale');

if (!$hasEnglish) {
    Environment::skip('No en_US or en_GB UTF-8 locale is installed, so the catalog cannot be read.');
}
Assert::match('en_%a%', setlocale(LC_MESSAGES, '0'), 'LC_MESSAGES moves to an English locale');

$dir = sys_get_temp_dir() . '/locale-info-' . getmypid();
$probeLocale = 'yy_PROBE';
register_shutdown_function(static function () use ($dir): void {
    foreach (glob($dir . '/*/LC_MESSAGES/*.mo') ?: [] as $file) {
        @unlink($file);
        @rmdir(dirname($file));
        @rmdir(dirname($file, 2));
    }
    @rmdir($dir);
});

// Catalog lookup through LANGUAGE is a GNU gettext behavior. Probe it with LANGUAGE set
// directly and a domain of its own, so the assertion below still depends on activate().
writeMessagesCatalog($dir, $probeLocale, ['Hello' => 'Ola']);
rename($dir . '/' . $probeLocale . '/LC_MESSAGES/messages.mo', $dir . '/' . $probeLocale . '/LC_MESSAGES/probe.mo');
bindtextdomain('probe', $dir);
putenv('LANGUAGE=' . $probeLocale);
$honorsLanguage = dgettext('probe', 'Hello') === 'Ola';
putenv('LANGUAGE');
if (!$honorsLanguage) {
    Environment::skip('This gettext runtime ignores LANGUAGE, so the selected locale catalog cannot be read.');
}

(new LocaleInfo($locale, null))->activate();
writeMessagesCatalog($dir, $locale, ['Hello' => 'Ola']);

bindtextdomain('messages', $dir);
bind_textdomain_codeset('messages', 'UTF-8');
Assert::same('Ola', dgettext('messages', 'Hello'), 'the catalog of the selected locale is read');

$localeInfo = (new LocaleInfo('POSIX', null))->getLocaleInfo();
foreach (['thousands_sep', 'mon_thousands_sep', 'mon_decimal_point'] as $key) {
    Assert::true(mb_check_encoding($localeInfo[$key], 'UTF-8'), "{$key} is valid UTF-8");
}
Assert::type('string', json_encode($localeInfo, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
