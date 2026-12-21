<?php

declare(strict_types=1);

use ChurchCRM\Authentication\WebAuthn\PasskeyCodec;
use ChurchCRM\Authentication\WebAuthn\PasskeyCounters;
use ChurchCRM\Authentication\WebAuthn\PasskeyRelyingParty;
use ChurchCRM\Service\StaffPasskeyService;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$binary = "\x00\xffa-b?c";
$encoded = PasskeyCodec::toBase64Url($binary);
Assert::notContains('+', $encoded);
Assert::notContains('/', $encoded);
Assert::notContains('=', $encoded);
Assert::same($binary, PasskeyCodec::fromBase64Url($encoded));
Assert::null(PasskeyCodec::fromBase64Url('not valid'));
Assert::null(PasskeyCodec::fromBase64Url(''));

Assert::same(0, PasskeyCounters::acceptedCount(0, 0));
Assert::same(0, PasskeyCounters::acceptedCount(0, null));
Assert::null(PasskeyCounters::acceptedCount(4, 0));
Assert::null(PasskeyCounters::acceptedCount(4, 4));
Assert::null(PasskeyCounters::acceptedCount(4, 3));
Assert::same(5, PasskeyCounters::acceptedCount(4, 5));

$rpId = 'church.example';
Assert::true(PasskeyRelyingParty::originMatches('https://church.example', $rpId));
Assert::true(PasskeyRelyingParty::originMatches('https://church.example:8443', $rpId));
Assert::false(PasskeyRelyingParty::originMatches('http://church.example', $rpId));
Assert::false(PasskeyRelyingParty::originMatches('https://evil.church.example', $rpId));
Assert::false(PasskeyRelyingParty::originMatches('https://church.example.evil', $rpId));
Assert::false(PasskeyRelyingParty::originMatches('https://church.example/extra', $rpId));
Assert::false(PasskeyRelyingParty::originMatches('https://user:secret@church.example', $rpId));
Assert::false(PasskeyRelyingParty::originMatches('https://church.example?x=1', $rpId));
Assert::false(PasskeyRelyingParty::originMatches('https://church.example', ''));
Assert::true(PasskeyRelyingParty::originMatches('http://localhost', 'localhost'));
Assert::true(PasskeyRelyingParty::originMatches('http://localhost:8080', 'localhost'));
Assert::false(PasskeyRelyingParty::originMatches('http://localhost.evil', 'localhost'));

Assert::false(StaffPasskeyService::satisfiesAuthenticatorRequirement());
