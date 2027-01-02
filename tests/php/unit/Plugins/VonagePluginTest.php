<?php

declare(strict_types=1);

use ChurchCRM\Plugins\Vonage\VonagePlugin;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';
require_once dirname(__DIR__, 4) . '/src/plugins/core/vonage/src/VonagePlugin.php';

final class TestableVonagePlugin extends VonagePlugin
{
    public ?string $lastTo = null;
    public ?string $lastMessage = null;

    public function __construct()
    {
        parent::__construct('');
    }

    public function sendSMS(string $to, string $message): bool
    {
        $this->lastTo = $to;
        $this->lastMessage = $message;

        return true;
    }
}

$plugin = new VonagePlugin('');

// US local number resolves using the church's country (NANP) and gets +1.
Assert::same('+13851415437', $plugin->formatPhoneNumberE164('3851415437', 'US'));
Assert::same('+13851415437', $plugin->formatPhoneNumberE164('(385) 141-5437', 'US'));
Assert::same('+15551234567', $plugin->formatPhoneNumberE164('5551234567', 'CA'));

// A number stored with + keeps its country code.
Assert::same('+4791234567', $plugin->formatPhoneNumberE164('+47 912 34 567', 'US'));
Assert::same('+525512345678', $plugin->formatPhoneNumberE164('+52 55 1234 5678', 'US'));
Assert::same('+33612345678', $plugin->formatPhoneNumberE164('+33 6 12 34 56 78', 'US'));
Assert::same('+447911123456', $plugin->formatPhoneNumberE164('+44 7911 123456', 'US'));
Assert::same('+79123456789', $plugin->formatPhoneNumberE164('+7 912 345 67 89', 'US'));

// Local numbers cannot be resolved without dialing data for non-NANP churches.
Assert::null($plugin->formatPhoneNumberE164('55 1234 5678', 'MX'));
Assert::null($plugin->formatPhoneNumberE164('06 12 34 56 78', 'FR'));
Assert::null($plugin->formatPhoneNumberE164('07911 123456', 'GB'));
Assert::null($plugin->formatPhoneNumberE164('91234567', 'NO'));
Assert::null($plugin->formatPhoneNumberE164('9123456789', 'RU'));

// +1 is added only for North American churches.
Assert::null($plugin->formatPhoneNumberE164('5551234567', 'FR'));

// Unresolvable or invalid numbers are not sent.
Assert::null($plugin->formatPhoneNumberE164('', 'US'));
Assert::null($plugin->formatPhoneNumberE164('555-1234', 'US'));
Assert::null($plugin->formatPhoneNumberE164('not-a-number', 'US'));

// A message outside GSM-7 is sent as Unicode.
Assert::same('unicode', VonagePlugin::smsTypeForMessage('Привет мир'));
Assert::same('text', VonagePlugin::smsTypeForMessage('Hello world'));

// Truncation never splits a multibyte character.
$testable = new TestableVonagePlugin();
$cyrillicMessage = str_repeat('Б', 170);
$testable->sendNotification('+15551234567', 'ChurchCRM', $cyrillicMessage);
Assert::same('+15551234567', $testable->lastTo);
Assert::same(160, mb_strlen($testable->lastMessage, 'UTF-8'));
Assert::true(str_ends_with($testable->lastMessage, '...'));
Assert::same('ChurchCRM: ' . str_repeat('Б', 157 - mb_strlen('ChurchCRM: ', 'UTF-8')) . '...', $testable->lastMessage);
