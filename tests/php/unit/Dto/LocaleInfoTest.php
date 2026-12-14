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
Assert::same('C', (new LocaleInfo('C', null))->activate(), 'an installed OS locale is returned as set');
Assert::same('C', getenv('LANGUAGE'));

$locale = 'xx_NOWHERE';
setlocale(LC_ALL, 'C');

Assert::false((new LocaleInfo($locale, null))->activate(), 'a missing OS locale is reported');
Assert::same($locale, getenv('LANGUAGE'), 'LANGUAGE names the selected locale');

if (!$hasEnglish) {
    Environment::skip('No en_US or en_GB UTF-8 locale is installed, so the catalog cannot be read.');
}
Assert::match('en_%a%', setlocale(LC_MESSAGES, '0'), 'LC_MESSAGES moves to an English locale');

// Catalog lookup through LANGUAGE is a GNU gettext behavior.
if (PHP_OS_FAMILY === 'Darwin') {
    return;
}

$dir = sys_get_temp_dir() . '/locale-info-' . getmypid();
$catalogDir = $dir . '/' . $locale . '/LC_MESSAGES';
register_shutdown_function(static function () use ($dir, $catalogDir, $locale): void {
    @unlink($catalogDir . '/messages.mo');
    @rmdir($catalogDir);
    @rmdir($dir . '/' . $locale);
    @rmdir($dir);
});

writeMessagesCatalog($dir, $locale, ['Hello' => 'Ola']);

bindtextdomain('messages', $dir);
bind_textdomain_codeset('messages', 'UTF-8');
Assert::same('Ola', dgettext('messages', 'Hello'), 'the catalog of the selected locale is read');
