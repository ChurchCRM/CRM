<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Emails\BaseEmail;
use ChurchCRM\Emails\notifications\ReleaseUpdateEmail;
use ChurchCRM\model\ChurchCRM\Config;
use Tester\Assert;

require dirname(__DIR__, 3) . '/bootstrap.php';

SystemURLs::init('/crm', ['https://example.org/crm'], APP_ROOT);
SystemConfig::init([
    (new Config())->setName('sChurchEmail')->setValue('office@example.org'),
    (new Config())->setName('sChurchName')->setValue('Example Church'),
    (new Config())->setName('sSMTPHost')->setValue('smtp.example.org'),
]);
$published = (new DateTimeImmutable('today'))->modify('-30 days')->format('Y-m-d');
$email = new ReleaseUpdateEmail('admin@example.org', '7.8.0', '7.9.0', 3, $published, [
    ['version' => '7.9.0', 'headlines' => ['Safer staff sign-in']],
    ['version' => '7.9.1', 'headlines' => ['Future release']],
], 'https://example.org/crm/admin/system/upgrade');
$mail = (new ReflectionProperty(BaseEmail::class, 'mail'))->getValue($email);
Assert::same('office@example.org', $mail->From);
Assert::same('Example Church', $mail->FromName);
Assert::same('smtp', $mail->Mailer);
Assert::same([['admin@example.org', '']], $mail->getToAddresses());
Assert::contains('7.8.0', $mail->Body);
Assert::contains('7.9.0', $mail->Body);
Assert::contains('Releases behind: 3', $mail->Body);
Assert::contains('30 days ago', $mail->Body);
Assert::contains('security and bug fixes', $mail->Body);
Assert::contains('Safer staff sign-in', $mail->Body);
Assert::notContains('Future release', $mail->Body);
Assert::contains('https://github.com/ChurchCRM/CRM/releases', $mail->Body);
Assert::contains('https://example.org/crm/admin/system/upgrade', $mail->Body);
