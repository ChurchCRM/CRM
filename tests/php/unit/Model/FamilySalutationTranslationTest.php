<?php

declare(strict_types=1);

use ChurchCRM\dto\LocaleInfo;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\Service\MailingLabelService;
use Propel\Runtime\Collection\ObjectCollection;
use Tester\Assert;
use Tester\Environment;

require dirname(__DIR__, 2) . '/bootstrap.php';

SystemURLs::init('', [], APP_ROOT);

$family = new class extends Family {
    public function getAdults(): array
    {
        return [];
    }
};
$family->setName('Smith');

$childNamesMethod = new ReflectionMethod(MailingLabelService::class, 'childNames');
$childNamesMethod->setAccessible(true);
$fiveChildren = [
    ['first' => 'A', 'last' => 'Smith'],
    ['first' => 'B', 'last' => 'Smith'],
    ['first' => 'C', 'last' => 'Smith'],
    ['first' => 'D', 'last' => 'Smith'],
    ['first' => 'E', 'last' => 'Smith'],
];

// Default English output is unchanged.
setlocale(LC_ALL, 'C');
putenv('LANGUAGE');
Assert::same('Smith Family', $family->getSalutation());
Assert::same('The Smith Family', $childNamesMethod->invoke(null, $fiveChildren, 'Smith'));

// Non-English locale translates both phrases and supports reordered placeholders.
$hasEnglish = setlocale(LC_ALL, 'en_US.UTF-8', 'en_US.utf8', 'en_GB.UTF-8', 'en_GB.utf8') !== false;
if (!$hasEnglish) {
    Environment::skip('No en_US or en_GB UTF-8 locale is installed, so the catalog cannot be read.');
}

$dir = sys_get_temp_dir() . '/family-salutation-' . getmypid();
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

$locale = 'es_ES';
(new LocaleInfo($locale, null))->activate();
writeMessagesCatalog($dir, $locale, [
    '%s Family' => 'Familia %s',
    'The %s Family' => 'La Familia %s',
]);
bindtextdomain('messages', $dir);
bind_textdomain_codeset('messages', 'UTF-8');

Assert::same('Familia Smith', $family->getSalutation());
Assert::same('La Familia Smith', $childNamesMethod->invoke(null, $fiveChildren, 'Smith'));
