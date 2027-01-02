<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Emails\signin\EmailChangeNoticeEmail;
use ChurchCRM\model\ChurchCRM\Person;
use Tester\Assert;

require dirname(__DIR__, 3) . '/bootstrap.php';

SystemURLs::init('', ['https://crm.example.org'], APP_ROOT);
SystemConfig::init();

$person = (new Person())->setFirstName('Mathew')->setEmail('new@example.org');

// Person who has not signed in to the Member Portal: email changed.
$plainChange = new EmailChangeNoticeEmail(
    'old@example.org',
    $person,
    'old@example.org',
    'new@example.org',
    EmailChangeNoticeEmail::BY_SOMEONE_ELSE,
    null,
    null,
    false,
);
$plainTokens = $plainChange->getTokens();
Assert::same('Mathew', $plainTokens['toName']);
Assert::false(isset($plainTokens['fullURL']), 'no confirmation button when not signed in');
Assert::contains('was changed from old@example.org to new@example.org.', $plainTokens['body']);
Assert::contains("If you didn't ask for this change, please contact the church office.", $plainTokens['body']);
Assert::notContains('signed out of the Member Portal', $plainTokens['body']);
Assert::notContains('cannot be used to sign in', $plainTokens['body']);

// Person who has not signed in to the Member Portal: email removed.
$plainRemoved = new EmailChangeNoticeEmail(
    'old@example.org',
    $person,
    'old@example.org',
    '',
    EmailChangeNoticeEmail::BY_SOMEONE_ELSE,
    null,
    null,
    false,
);
$removedBody = $plainRemoved->getTokens()['body'];
Assert::contains('The email address old@example.org was removed from your record at', $removedBody);
Assert::contains("If you didn't ask for this change, please contact the church office.", $removedBody);
Assert::notContains('signed out of the Member Portal', $removedBody);

// Person who has signed in: email changed with confirmation link.
$expires = new DateTimeImmutable('2026-12-21 11:30:00');
$signedInChange = new EmailChangeNoticeEmail(
    'old@example.org',
    $person,
    'old@example.org',
    'new@example.org',
    EmailChangeNoticeEmail::BY_SOMEONE_ELSE,
    'https://crm.example.org/portal/email/confirm/abc',
    $expires,
    true,
);
$signedInTokens = $signedInChange->getTokens();
Assert::same('https://crm.example.org/portal/email/confirm/abc', $signedInTokens['fullURL']);
Assert::contains('You have been signed out of the Member Portal on every device.', $signedInTokens['body']);
Assert::contains('use the button below to confirm it', $signedInTokens['body']);

// Escaping of hostile values in rendered HTML.
$hostilePerson = (new Person())->setFirstName('<b>Mathew</b>')->setEmail('new@example.org');
$hostile = new EmailChangeNoticeEmail(
    'old@example.org',
    $hostilePerson,
    'old@example.org',
    '<script>alert(1)</script>@example.org',
    EmailChangeNoticeEmail::BY_SOMEONE_ELSE,
    null,
    null,
    false,
);
$html = (new ReflectionMethod($hostile, 'buildMessage'))->invoke($hostile);
Assert::notContains('<script>', $html, 'template values are escaped');
Assert::notContains('<b>Mathew</b>', $html);
Assert::contains('&lt;script&gt;', $html);
