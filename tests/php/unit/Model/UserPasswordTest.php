<?php

declare(strict_types=1);

namespace ChurchCRM\Authentication;

use ChurchCRM\model\ChurchCRM\User;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

// Simulate a fixed verification duration while still checking real passwords.
$clock = 0;
$verifiedCosts = [];
$sleeps = [];

function hrtime(bool $asNumber): int
{
    return $GLOBALS['clock'];
}

function password_verify(string $password, string $hash): bool
{
    $GLOBALS['verifiedCosts'][] = password_get_info($hash)['options']['cost'];
    $GLOBALS['clock'] += 20_000_000;

    return \password_verify($password, $hash);
}

function usleep(int $microseconds): void
{
    $GLOBALS['sleeps'][] = $microseconds;
}

$checkPassword = static function (
    string $name,
    User $user,
    string $password,
    bool $expected,
    int $cost = 12,
    array $expectedSleeps = [],
): void {
    $GLOBALS['verifiedCosts'] = [];
    $GLOBALS['sleeps'] = [];
    Assert::same($expected, $user->isPasswordValid($password), $name);
    Assert::same([$cost], $GLOBALS['verifiedCosts'], $name . ': bcrypt verification cost');
    Assert::same($expectedSleeps, $GLOBALS['sleeps'], $name . ': padding in microseconds');
};

$bcrypt = new User();
$bcrypt->setPassword($bcrypt->hashPassword('correct horse'));
$checkPassword('bcrypt account, right password', $bcrypt, 'correct horse', true);
$checkPassword('bcrypt account, wrong password', $bcrypt, 'wrong', false);
$checkPassword('bcrypt account, blank password', $bcrypt, '', false);
$checkPassword('bcrypt account, password of spaces', $bcrypt, '   ', false);

$blankHash = new User();
$blankHash->setPassword($blankHash->hashPassword(''));
$checkPassword('account holding a hash of a blank password, blank password', $blankHash, '', false);

$md5 = new User();
$md5->setPassword('3cb4e732631f47e6eb961f34554b7cde');
$checkPassword('legacy MD5 account, wrong password', $md5, 'wrong', false);
$checkPassword('legacy MD5 account, blank password', $md5, '', false);

$sha = new User();
$sha->setPassword(hash('sha256', 'correct horse'));
$checkPassword('legacy SHA-256 account, wrong password', $sha, 'wrong', false);

$cost10 = new User();
$cost10->setPassword(password_hash('correct horse', PASSWORD_BCRYPT, ['cost' => 10]));
// Two missing bcrypt cost steps require three times the measured verification time in padding.
$checkPassword('cost-10 account, wrong password', $cost10, 'wrong', false, 10, [60_000]);
