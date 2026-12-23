<?php

declare(strict_types=1);

use ChurchCRM\Authentication\WebAuthn\PasskeyCodec;
use ChurchCRM\Authentication\WebAuthn\PasskeyCounters;
use ChurchCRM\Authentication\WebAuthn\PasskeyRelyingParty;
use ChurchCRM\Bootstrapper;
use ChurchCRM\model\ChurchCRM\UserPasskey;
use ChurchCRM\model\ChurchCRM\UserPasskeyQuery;
use ChurchCRM\Service\StaffPasskeyService;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

Bootstrapper::init('127.0.0.1', '3306', 'churchcrm', 'changeme', 'churchcrm', '', false, ['http://localhost']);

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

$site = 'https://church.example';
Assert::true(PasskeyRelyingParty::originMatches('https://church.example', $site));
Assert::true(PasskeyRelyingParty::originMatches('https://church.example:443', $site));
Assert::true(PasskeyRelyingParty::originMatches('https://church.example', 'https://church.example:443'));
Assert::false(PasskeyRelyingParty::originMatches('https://church.example:8443', $site));
Assert::true(PasskeyRelyingParty::originMatches('https://church.example:8443', 'https://church.example:8443'));
Assert::false(PasskeyRelyingParty::originMatches('http://church.example', $site));
Assert::false(PasskeyRelyingParty::originMatches('https://evil.church.example', $site));
Assert::false(PasskeyRelyingParty::originMatches('https://church.example.evil', $site));
Assert::false(PasskeyRelyingParty::originMatches('https://church.example/extra', $site));
Assert::false(PasskeyRelyingParty::originMatches('https://user:secret@church.example', $site));
Assert::false(PasskeyRelyingParty::originMatches('https://church.example?x=1', $site));
Assert::false(PasskeyRelyingParty::originMatches('https://church.example', ''));
Assert::true(PasskeyRelyingParty::originMatches('http://localhost', 'http://localhost'));
Assert::true(PasskeyRelyingParty::originMatches('http://localhost:80', 'http://localhost'));
Assert::true(PasskeyRelyingParty::originMatches('http://localhost', 'http://localhost:80'));
Assert::false(PasskeyRelyingParty::originMatches('http://localhost:8080', 'http://localhost'));
Assert::true(PasskeyRelyingParty::originMatches('http://localhost:8080', 'http://localhost:8080'));
Assert::false(PasskeyRelyingParty::originMatches('http://localhost.evil', 'http://localhost'));

// Member Portal keeps the pre-port check: same HTTPS host, any public port.
Assert::true(PasskeyRelyingParty::originMatchesHost('https://church.example', 'church.example'));
Assert::true(PasskeyRelyingParty::originMatchesHost('https://church.example:8443', 'church.example'));
Assert::false(PasskeyRelyingParty::originMatchesHost('http://church.example', 'church.example'));
Assert::true(PasskeyRelyingParty::originMatchesHost('http://localhost:8080', 'localhost'));
Assert::false(PasskeyRelyingParty::originMatchesHost('https://evil.church.example', 'church.example'));

Assert::false(StaffPasskeyService::satisfiesAuthenticatorRequirement());

$forced = new \ChurchCRM\model\ChurchCRM\User();
$forced->setNeedPasswordChange(true);
Assert::false(StaffPasskeyService::enrollmentAllowed($forced));
Assert::false(StaffPasskeyService::enrollmentAllowed(null));

// A zero-counter passkey removed during the assertion must not open a session.
$hash = hash('sha256', 'staff-passkey-policy-zero-counter');
UserPasskeyQuery::create()->filterByCredentialHash($hash)->delete();
$passkey = (new UserPasskey())
    ->setUserId(1)
    ->setCredentialId('c3RhZmYtcGFzc2tleS1wb2xpY3k')
    ->setCredentialHash($hash)
    ->setPublicKey('policy-test')
    ->setSignCount(0)
    ->setCreatedAt(new DateTimeImmutable('now'));
$passkey->save();
$passkeyId = (int) $passkey->getId();
Assert::true(StaffPasskeyService::recordAssertionUse($passkeyId, 0, 0));
UserPasskeyQuery::create()->filterById($passkeyId)->delete();
Assert::false(StaffPasskeyService::recordAssertionUse($passkeyId, 0, 0));
