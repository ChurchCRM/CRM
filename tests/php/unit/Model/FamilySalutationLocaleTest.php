<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\Service\MailingLabelService;
use Tester\Assert;
use Tester\Environment;

require dirname(__DIR__, 2) . '/bootstrap.php';

SystemURLs::init('', [], APP_ROOT);
SystemConfig::init();

$family = new Family();
$family->setName('Smith');
$family->addPerson((new Person())->setFirstName('Child')->setLastName('Smith')->setFmrId(3));

$fiveChildren = [
    ['first' => 'One', 'last' => 'Smith'],
    ['first' => 'Two', 'last' => 'Smith'],
    ['first' => 'Three', 'last' => 'Smith'],
    ['first' => 'Four', 'last' => 'Smith'],
    ['first' => 'Five', 'last' => 'Smith'],
];
$childNames = new ReflectionMethod(MailingLabelService::class, 'childNames');

// English defaults stay unchanged.
Assert::same('Smith Family', $family->getSalutation());
Assert::same('The Smith Family', $childNames->invoke(null, $fiveChildren, 'Smith'));

// Compile temporary catalogs with reversed word order to verify full-phrase gettext() substitution.
$tmpDir = sys_get_temp_dir() . '/crm-family-salutation-locale-' . getmypid();
$locale = 'yy_SALUT';
$moPath = $tmpDir . '/' . $locale . '/LC_MESSAGES/messages.mo';
$probeMoPath = $tmpDir . '/' . $locale . '/LC_MESSAGES/probe.mo';
writeMessagesCatalog($tmpDir, $locale, [
    'Hello' => 'Ola',
    '%s Family' => 'Familia %s',
    'The %s Family' => 'La Familia %s',
]);
copy($moPath, $probeMoPath);
register_shutdown_function(static function () use ($tmpDir, $locale, $moPath, $probeMoPath): void {
    foreach ([$probeMoPath, $moPath] as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
    @rmdir($tmpDir . '/' . $locale . '/LC_MESSAGES');
    @rmdir($tmpDir . '/' . $locale);
    @rmdir($tmpDir);
});

$messagesLocale = setlocale(
    LC_MESSAGES,
    'fr_FR.UTF-8',
    'fr_FR.utf8',
    'fr_FR',
    'en_US.UTF-8',
    'en_US.utf8',
    'en_GB.UTF-8',
    'en_GB.utf8',
);
putenv('LC_ALL');
putenv('LANGUAGE=' . $locale);
putenv('LC_MESSAGES=' . ($messagesLocale !== false ? $messagesLocale : 'C'));
bindtextdomain('probe', $tmpDir);
bindtextdomain('messages', $tmpDir);
bind_textdomain_codeset('messages', 'UTF-8');
textdomain('messages');

// Probe gettext resolution independently so the salutation assertions are never circular.
$hostTranslates = dgettext('probe', 'Hello') === 'Ola';
if (!$hostTranslates) {
    putenv('LANGUAGE');
    putenv('LC_MESSAGES');
    Environment::skip('Host gettext does not resolve temporary catalogs through LANGUAGE.');
}

Assert::same('Familia Smith', $family->getSalutation());
Assert::same('La Familia Smith', $childNames->invoke(null, $fiveChildren, 'Smith'));

putenv('LANGUAGE');
putenv('LC_MESSAGES');
