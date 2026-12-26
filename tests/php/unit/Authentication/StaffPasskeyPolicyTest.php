<?php

declare(strict_types=1);

use ChurchCRM\Authentication\WebAuthn\PasskeyCodec;
use ChurchCRM\Authentication\WebAuthn\PasskeyCounters;
use ChurchCRM\Authentication\WebAuthn\PasskeyRelyingParty;
use ChurchCRM\Authentication\WebAuthn\StaffPasskeySite;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\StaffPasskeyService;
use Slim\Psr7\Factory\ServerRequestFactory;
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

$hash = 'stored-password-hash';
$stamp = hash('sha256', $hash);
Assert::true(StaffPasskeyService::passwordStampMatches($stamp, $hash));
Assert::false(StaffPasskeyService::passwordStampMatches(null, $hash));
Assert::false(StaffPasskeyService::passwordStampMatches('', $hash));
Assert::false(StaffPasskeyService::passwordStampMatches($stamp, 'replacement-password-hash'));
Assert::false(StaffPasskeyService::signInAllowed(null));
Assert::false(StaffPasskeyService::enrollmentAllowed(null));

$requests = new ServerRequestFactory();
$request = static fn (string $uri, string $host) => $requests->createServerRequest('GET', $uri, ['HTTP_HOST' => $host]);

SystemURLs::init('', ['https://church.example/'], APP_ROOT);
Assert::null(PasskeyRelyingParty::requestIssue($request('https://church.example/session/begin', 'church.example')));
Assert::true(PasskeyRelyingParty::requestOriginMatchesSite($request('https://church.example/session/begin', 'church.example')));
Assert::true(PasskeyRelyingParty::requestOriginMatchesSite($request('https://church.example/session/begin', 'church.example:443')));
Assert::null(PasskeyRelyingParty::requestIssue($request('https://church.example:8443/session/begin', 'church.example:8443')));
Assert::false(PasskeyRelyingParty::requestOriginMatchesSite($request('https://church.example:8443/session/begin', 'church.example:8443')));

SystemURLs::init('', ['https://church.example:8443/'], APP_ROOT);
Assert::true(PasskeyRelyingParty::requestOriginMatchesSite($request('https://church.example:8443/session/begin', 'church.example:8443')));
Assert::false(PasskeyRelyingParty::requestOriginMatchesSite($request('https://church.example/session/begin', 'church.example')));

SystemURLs::init('', ['http://localhost/'], APP_ROOT);
Assert::null(PasskeyRelyingParty::requestIssue($request('http://localhost/session/begin', 'localhost')));
Assert::true(PasskeyRelyingParty::requestOriginMatchesSite($request('http://localhost/session/begin', 'localhost')));
Assert::false(PasskeyRelyingParty::requestOriginMatchesSite($request('http://localhost:8080/session/begin', 'localhost:8080')));
// Portal availability still ignores the public port.
Assert::null(PasskeyRelyingParty::requestIssue($request('http://localhost:8080/portal/login', 'localhost:8080')));

SystemURLs::init('', ['http://church.example/'], APP_ROOT);
Assert::same(gettext('Passkeys need the site to be served over HTTPS. Staff are not offered passkeys until it is.'), StaffPasskeySite::configProblem());
SystemURLs::init('', ['https://192.0.2.10/'], APP_ROOT);
Assert::same(gettext('Passkeys need a host name, not an IP address, in the site address.'), StaffPasskeySite::configProblem());
SystemURLs::init('', [''], APP_ROOT);
Assert::same(gettext('Passkeys need the site address to be set in Config.php.'), StaffPasskeySite::configProblem());
SystemURLs::init('', ['https://church.example/'], APP_ROOT);
Assert::null(StaffPasskeySite::configProblem());
SystemURLs::init('', ['http://localhost/'], APP_ROOT);
Assert::null(StaffPasskeySite::configProblem());
