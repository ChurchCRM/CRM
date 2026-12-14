<?php

declare(strict_types=1);

use ChurchCRM\model\ChurchCRM\User;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

const FLOOR_MS = 20.0;

$checkPassword = static function (string $name, User $user, string $password, bool $expected): void {
    $start = hrtime(true);
    $valid = $user->isPasswordValid($password);
    $ms = (hrtime(true) - $start) / 1e6;
    Assert::same($expected, $valid, $name);
    Assert::true($ms >= FLOOR_MS, $name . ': bcrypt work takes at least ' . FLOOR_MS . ' ms, got ' . $ms);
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

// A hash saved before PHP 8.4 has cost 10. A wrong password against it must
// take about as long as the refusals' cost-12 check, so verifyAtTimingCost()
// pads the cost-10 verify by waiting out the two missing cost steps: bcrypt
// work doubles per step, so the padded check takes about four times the raw
// cost-10 verify. Assert that stretch against the raw verify, not against
// the refusal's wall-clock time: the refusal is all CPU work while the
// padded check is a quarter CPU plus a usleep() wait, so runner load
// stretches the two sides differently and a ratio between them flakes on a
// busy runner. The padding is a multiple of the measured verify time, so
// both sides of this ratio scale together under load and load cancels out.
// With the padding removed the ratio is about 1; with only one of the two
// missing steps waited out it is about 2.
$timed = static function (callable $work): float {
    $start = hrtime(true);
    $work();

    return (hrtime(true) - $start) / 1e6;
};
$cost10 = new User();
$cost10->setPassword(password_hash('correct horse', PASSWORD_BCRYPT, ['cost' => 10]));
// Warm up both paths once: a first call can carry one-off class-loading
// costs that are not bcrypt work.
$timed(static fn () => password_verify('wrong', $cost10->getPassword()));
$timed(static fn () => $cost10->isPasswordValid('wrong'));
$ratios = [];
for ($sample = 0; $sample < 7; $sample++) {
    $rawMs = $timed(static fn () => password_verify('wrong', $cost10->getPassword()));
    $paddedMs = $timed(static fn () => $cost10->isPasswordValid('wrong'));
    $ratios[] = $paddedMs / $rawMs;
}
sort($ratios);
Assert::false($cost10->isPasswordValid('wrong'));
Assert::true($ratios[3] >= 2.5, 'Cost-10 check is padded to the sign-in refusal cost');
