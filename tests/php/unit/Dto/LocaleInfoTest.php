<?php

declare(strict_types=1);

use ChurchCRM\dto\LocaleInfo;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\LocaleService;
use Tester\Assert;
use Tester\Environment;

require dirname(__DIR__, 2) . '/bootstrap.php';

SystemURLs::init('', [], APP_ROOT);

$hasEnglish = setlocale(LC_ALL, 'en_US.UTF-8', 'en_US.utf8', 'en_GB.UTF-8', 'en_GB.utf8') !== false;

$unknown = new LocaleInfo('xx_NOWHERE', 'zz_NOWHERE');
Assert::same('en_US', $unknown->getLocale(), 'an unknown locale is US English');
Assert::same('en_US', $unknown->getSystemLocale());
Assert::same('en-US', $unknown->getLanguageTag());
Assert::same('US', $unknown->getLocaleConfigArray()['countryCode']);
Assert::same('en_US', (new LocaleInfo('', null))->getLocale(), 'an unset locale is US English');
Assert::same('de_DE', (new LocaleInfo('de_DE', 'zz_NOWHERE'))->getLocale(), 'an unknown user locale keeps the church one');

$locale = null;
foreach (LocaleService::getSupportedLocales() as $supported) {
    $code = $supported['locale'];
    if (setlocale(LC_ALL, $code . '.UTF-8', $code . '.utf8', $code) === false) {
        $locale = $code;
        break;
    }
}
if ($locale === null) {
    Environment::skip('Every supported locale is installed, so a missing OS locale cannot be tested.');
}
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
