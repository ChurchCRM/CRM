<?php

declare(strict_types=1);

namespace ChurchCRM\Service;

use ChurchCRM\dto\Prerequisite;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

function gettext(string $message): string
{
    return 'TR:' . $message;
}

function curl_init(string $url): object
{
    return new \stdClass();
}

function curl_setopt_array(object $handle, array $options): bool
{
    $GLOBALS['prereqPayloads'][] = json_decode($options[CURLOPT_POSTFIELDS], true, 512, JSON_THROW_ON_ERROR);

    return true;
}

function curl_exec(object $handle): string
{
    return 'Ok';
}

function curl_getinfo(object $handle, int $option): int
{
    return 200;
}

putenv('CHURCHCRM_DISABLE_POSTHOG_TELEMETRY');
putenv('PHP_TEST_DISPOSABLE_DB');
(new \ReflectionProperty(TelemetryService::class, 'gitCheckoutOverride'))->setValue(null, false);
SystemURLs::init('', [], APP_ROOT);

$value = static fn (string $value): object => new class($value) {
    public function __construct(private string $value) {}
    public function getValue(): string { return $this->value; }
    public function setValue(string $value): void { $this->value = $value; }
    public function getType(): string { return 'internal'; }
};
$configs = new \ReflectionProperty(SystemConfig::class, 'configs');
$configs->setValue(null, [
    'sInstallDataProfile' => $value('production'),
    'sSystemID' => $value('church-guid'),
    'sLanguage' => $value('fr_FR'),
]);

$checks = array_merge(
    AppIntegrityService::getApplicationPrerequisites(),
    AppIntegrityService::getFilesystemPrerequisites()
);

foreach ($checks as $check) {
    Assert::false(str_starts_with($check->getTelemetryName(), 'TR:'), $check->getTelemetryName());
}

$phpXml = array_values(array_filter(
    $checks,
    static fn (Prerequisite $check): bool => $check->getTelemetryName() === 'PHP XML'
));
Assert::count(1, $phpXml);
Assert::same('TR:PHP XML', $phpXml[0]->getName());

$GLOBALS['prereqPayloads'] = [];
TelemetryService::captureSetupChecksBypassed([
    'TR:PHP XML',
    'Images folder is writeable',
    'Release check',
]);

Assert::count(1, $GLOBALS['prereqPayloads']);
Assert::same('setup_checks_bypassed', $GLOBALS['prereqPayloads'][0]['event']);
Assert::same(
    ['PHP XML', 'Images folder is writeable', 'Release check'],
    $GLOBALS['prereqPayloads'][0]['properties']['failed_checks']
);
