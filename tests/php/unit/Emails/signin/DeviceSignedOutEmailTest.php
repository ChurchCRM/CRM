<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Emails\signin\DeviceSignedOutEmail;
use ChurchCRM\model\ChurchCRM\Person;
use Tester\Assert;

require dirname(__DIR__, 3) . '/bootstrap.php';

SystemURLs::init('', ['https://crm.example.org'], APP_ROOT);
SystemConfig::init();

$person = (new Person())->setFirstName('Jon')->setEmail(' jon@example.org ');
$when = new DateTimeImmutable('2026-12-21 09:30:00');

$withLabel = new DeviceSignedOutEmail($person, 'Chrome · macOS', $when, '203.0.113.7');
$tokens = $withLabel->getTokens();
Assert::same('https://crm.example.org/portal/devices', $tokens['fullURL'], 'the button opens Sign-in and devices');
Assert::same('Jon', $tokens['toName']);
Assert::contains('to remember (Chrome · macOS), because its saved sign-in was used twice.', $tokens['body']);
Assert::contains('The repeated sign-in came from IP address 203.0.113.7.', $tokens['body']);
Assert::contains('Sign out every device', $tokens['body']);

$withoutLabel = (new DeviceSignedOutEmail($person, null, $when, null))->getTokens()['body'];
Assert::contains('Member Portal to remember, because its saved sign-in was used twice.', $withoutLabel, 'no empty brackets without a label');
Assert::contains('The IP address of the repeated sign-in is unknown.', $withoutLabel);

$hostile = new DeviceSignedOutEmail($person, '<b>Chrome</b>', $when, '<script>alert(1)</script>');
$html = (new ReflectionMethod($hostile, 'buildMessage'))->invoke($hostile);
Assert::notContains('<script>', $html, 'template values are escaped');
Assert::notContains('<b>Chrome</b>', $html);
Assert::contains('&lt;script&gt;', $html);
