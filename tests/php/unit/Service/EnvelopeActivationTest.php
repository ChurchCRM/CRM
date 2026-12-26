<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\Service\EnvelopeService;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$configs = new ReflectionProperty(SystemConfig::class, 'configs');
$flag = static function (string $stored): object {
    return new class($stored) {
        public function __construct(private readonly string $stored) {}

        public function getBooleanValue(): bool
        {
            return boolval($this->stored);
        }
    };
};
$set = static function (string $donation, string $person) use ($configs, $flag): void {
    $configs->setValue(null, [
        'bUseDonationEnvelopes' => $flag($donation),
        'bPersonEnvelopeNumbers' => $flag($person),
    ]);
};

$set('1', '0');
Assert::true(EnvelopeService::activatingPersonEnvelopes('bPersonEnvelopeNumbers', '1'));
Assert::true(EnvelopeService::activatingPersonEnvelopes('bPersonEnvelopeNumbers', '2'));
Assert::true(EnvelopeService::activatingPersonEnvelopes('bPersonEnvelopeNumbers', 'true'));
Assert::true(EnvelopeService::activatingPersonEnvelopes('bPersonEnvelopeNumbers', 'false'));
Assert::true(EnvelopeService::activatingPersonEnvelopes('bPersonEnvelopeNumbers', 2));
Assert::true(EnvelopeService::activatingPersonEnvelopes('bPersonEnvelopeNumbers', true));
Assert::false(EnvelopeService::activatingPersonEnvelopes('bPersonEnvelopeNumbers', '0'));
Assert::false(EnvelopeService::activatingPersonEnvelopes('bPersonEnvelopeNumbers', ''));
Assert::false(EnvelopeService::activatingPersonEnvelopes('bPersonEnvelopeNumbers', 0));
Assert::false(EnvelopeService::activatingPersonEnvelopes('bPersonEnvelopeNumbers', false));
Assert::false(EnvelopeService::activatingPersonEnvelopes('bUseDonationEnvelopes', '1'));

$set('0', '1');
Assert::true(EnvelopeService::activatingPersonEnvelopes('bUseDonationEnvelopes', '1'));
Assert::true(EnvelopeService::activatingPersonEnvelopes('bUseDonationEnvelopes', '2'));
Assert::false(EnvelopeService::activatingPersonEnvelopes('bUseDonationEnvelopes', '0'));
Assert::false(EnvelopeService::activatingPersonEnvelopes('bPersonEnvelopeNumbers', '1'));

$set('0', '0');
Assert::false(EnvelopeService::activatingPersonEnvelopes('bPersonEnvelopeNumbers', '1'));
Assert::false(EnvelopeService::activatingPersonEnvelopes('bUseDonationEnvelopes', '1'));

$set('1', '1');
Assert::false(EnvelopeService::activatingPersonEnvelopes('bPersonEnvelopeNumbers', '1'));
Assert::false(EnvelopeService::activatingPersonEnvelopes('bUseDonationEnvelopes', '0'));

$set('1', '0');
Assert::false(EnvelopeService::activatingPersonEnvelopes('sChurchName', '1'));
