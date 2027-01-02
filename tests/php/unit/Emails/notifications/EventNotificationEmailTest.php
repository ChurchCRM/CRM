<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Emails\BaseEmail;
use ChurchCRM\Emails\notifications\EventNotificationEmail;
use ChurchCRM\model\ChurchCRM\Config;
use Tester\Assert;

require dirname(__DIR__, 3) . '/bootstrap.php';

SystemURLs::init('/crm', ['https://example.org/crm'], APP_ROOT);

// There is no database here, so looking up a recipient fails: returning quietly means nothing was looked up.
$send = static function (string $enabled, string $recipients): void {
    SystemConfig::init([
        (new Config())->setName(EventNotificationEmail::FAMILY_NOTE)->setValue($enabled),
        (new Config())->setName('sEventNotificationRecipientIDs')->setValue($recipients),
    ]);
    EventNotificationEmail::sendIfConfigured(EventNotificationEmail::FAMILY_NOTE, 'New Family Note', 'Smith', 'https://example.org/crm/people/family/7', 'View Family Page');
};
Assert::noError(static fn () => $send('0', '1'));
Assert::noError(static fn () => $send('1', ''));
Assert::exception(static fn () => $send('1', '1'), Throwable::class);

$email = new EventNotificationEmail(
    ['office@example.org', 'pastor@example.org'],
    'New Family Note',
    'A note was added to the <Smith> family.',
    'https://example.org/crm/people/family/7',
    'View Family Page',
);
$mail = (new ReflectionProperty(BaseEmail::class, 'mail'))->getValue($email);
Assert::same('New Family Note', $mail->Subject);
Assert::same([['office@example.org', ''], ['pastor@example.org', '']], $mail->getToAddresses());
Assert::contains('A note was added to the &lt;Smith&gt; family.', $mail->Body);
Assert::contains('https://example.org/crm/people/family/7', $mail->Body);
Assert::contains('View Family Page', $mail->Body);
