<?php

declare(strict_types=1);

use ChurchCRM\model\ChurchCRM\Pledge;
use ChurchCRM\Service\CanadianGiftReviewService as Review;
use Tester\Assert;

require __DIR__ . '/../../bootstrap.php';

Assert::same(3000, Review::eligibleCents(5000, 2000, 'Fundraising meal'));
Assert::same(2000, Review::eligibleCents(10000, 8000, 'Meal and admission'));
Assert::same(9200, Review::eligibleCents(10000, 800, 'Token mug'));
Assert::same(1, Review::eligibleCents(5, 4, 'Token'));
Assert::exception(fn () => Review::eligibleCents(4, 4, 'Token'), InvalidArgumentException::class);
Assert::contains('80%', Assert::exception(fn () => Review::eligibleCents(10000, 8001, 'Meal'), InvalidArgumentException::class)->getMessage());
Assert::exception(fn () => Review::eligibleCents(5000, 2000, ' '), InvalidArgumentException::class, '%a%description%a%');
Assert::exception(fn () => Review::eligibleCents(0, 0, ''), InvalidArgumentException::class);
Assert::exception(fn () => Review::eligibleCents(5000, -1, ''), InvalidArgumentException::class);

$payment = static fn (int $id, string $amount, string $date): Pledge => (new Pledge())
    ->setId($id)->setFamId(4)->setAmount($amount)->setDate($date)->setGroupKey('ledger suggestion');

$first = $payment(10, '15.00', '2025-12-31');
$second = $payment(11, '35.00', '2025-12-31');
$groups = Review::groups([$first, $second], [10 => 10, 11 => 10]);
Assert::same([10, 11], array_keys($groups[10]));
Assert::same(3000, Review::eligibleCents(Review::groupGross($groups[10], '2025-12-31'), 2000, 'Meal'));
Assert::count(2, Review::groups([$first, $second], [10 => 10, 11 => 11]));
Assert::exception(fn () => Review::groups([$first, $second], [10 => 11, 11 => 10]), InvalidArgumentException::class);
Assert::exception(fn () => Review::groups([$first, $second], [10 => 10]), InvalidArgumentException::class);
Assert::exception(fn () => Review::groups([$first, $second], [10 => 99, 11 => 99, 99 => 99]), InvalidArgumentException::class);
Assert::exception(fn () => Review::groupGross([$first, $payment(12, '35.00', '2025-12-30')], '2025-12-31'), InvalidArgumentException::class);

Assert::same(['gross_cents' => 15000, 'advantage_cents' => 2000, 'eligible_cents' => 13000], Review::totals([
    ['gross_cents' => 10000, 'advantage_cents' => 0, 'eligible_cents' => 10000],
    ['gross_cents' => 5000, 'advantage_cents' => 2000, 'eligible_cents' => 3000],
]));
$unchanged = Review::sourceToken([$first, $second]);
Assert::same($unchanged, Review::sourceToken([$second, $first]));
$first->setAmount('15.01');
Assert::notSame($unchanged, Review::sourceToken([$first, $second]));
