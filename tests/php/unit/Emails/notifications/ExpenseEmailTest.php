<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Emails\notifications\ExpenseEmail;
use ChurchCRM\model\ChurchCRM\Config;
use ChurchCRM\Service\ExpenseNotificationService;
use Tester\Assert;

require dirname(__DIR__, 3) . '/bootstrap.php';

SystemURLs::init('/crm', ['https://example.org/crm'], APP_ROOT);
SystemConfig::init([
    (new Config())->setName('sChurchEmail')->setValue('office@example.org'),
    (new Config())->setName('sSMTPHost')->setValue('smtp.example.org'),
    (new Config())->setName('sExpenseNotificationRecipientIDs')->setValue('4, 7,x,7'),
]);

$finance = new ExpenseEmail(['fin@example.org'], 'arrived', 12, 'Ann Lee', '$12.34', 'Lunch for the youth group', '', true, 'Sam');
$body = $finance->getTokens()['body'];
Assert::contains('Ann Lee', $body);
Assert::contains('Lunch for the youth group', $body);
$mail = (new ReflectionProperty(ExpenseEmail::class, 'mail'))->getValue($finance);
Assert::contains('https://example.org/crm/finance/expenses/12', $mail->Body);

$sentBack = new ExpenseEmail(['ann@example.org'], 'return', 12, 'Ann Lee', '$12.34', 'Lunch', 'Please add the date', false);
Assert::contains('Please add the date', $sentBack->getTokens()['body']);
$mail = (new ReflectionProperty(ExpenseEmail::class, 'mail'))->getValue($sentBack);
Assert::contains('https://example.org/crm/portal/expenses/12', $mail->Body);
Assert::same('Your expense request was sent back', $mail->Subject);

Assert::same([4, 7], ExpenseNotificationService::recipientIds());
