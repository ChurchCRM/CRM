<?php

declare(strict_types=1);

use ChurchCRM\Bootstrapper;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\LocaleService;
use ChurchCRM\Utils\LoggerUtils;
use Monolog\Handler\TestHandler;
use Tester\Assert;
use Tester\Environment;

require dirname(__DIR__, 2) . '/bootstrap.php';

SystemURLs::init('', [], APP_ROOT);

// Without a database the telemetry handler reports its missing settings through error_log().
ini_set('error_log', (string) tempnam(sys_get_temp_dir(), 'crm-in-locale-'));
$logged = new TestHandler();
LoggerUtils::getAppLogger()->pushHandler($logged);

// Real catalog entries: one this host lacks and one it has.
$installed = $missing = null;
foreach (LocaleService::getSupportedLocales() as $supported) {
    $code = $supported['locale'];
    if (setlocale(LC_ALL, $code . '.UTF-8', $code . '.utf8', $code) === false) {
        $missing ??= $code;
    } else {
        $installed ??= $code;
    }
}
setlocale(LC_ALL, 'C');
if ($installed === null || $missing === null) {
    Environment::skip('Needs one installed and one missing OS locale.');
}

$before = setlocale(LC_ALL, '0');
$beforeLanguage = getenv('LANGUAGE');

Assert::same('built', Bootstrapper::inLocale($missing, static fn (): string => 'built'), 'a locale the server lacks: the work still runs');
Assert::true($logged->hasWarningThatContains('Failed to set locale'), 'a locale the server lacks: a warning is logged');
Assert::same($before, setlocale(LC_ALL, '0'), 'a locale the server lacks: the request locale is back');

$logged->clear();
Bootstrapper::inLocale($installed, static fn (): null => null);
Assert::false($logged->hasWarningRecords(), 'a locale the server has: no warning');
Assert::same($before, setlocale(LC_ALL, '0'), 'a locale the server has: the request locale is back');

Assert::same($beforeLanguage, getenv('LANGUAGE'), 'the request catalog selection is restored');
Assert::exception(static function () use ($installed): void {
    Bootstrapper::inLocale($installed, static function () use ($installed): never {
        Assert::same($installed, getenv('LANGUAGE'));
        throw new RuntimeException('render failed');
    });
}, RuntimeException::class, 'render failed');
Assert::same($beforeLanguage, getenv('LANGUAGE'), 'the catalog selection is restored after a rendering error');
Assert::same($before, setlocale(LC_ALL, '0'), 'the OS locale is restored after a rendering error');
