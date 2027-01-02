<?php

namespace ChurchCRM\Service;

use ChurchCRM\model\ChurchCRM\CanadianGiftReview;
use ChurchCRM\model\ChurchCRM\CanadianGiftReviewQuery;
use ChurchCRM\model\ChurchCRM\CanadianGiftSource;
use ChurchCRM\model\ChurchCRM\CanadianGiftSourceQuery;
use ChurchCRM\model\ChurchCRM\Map\CanadianGiftReviewTableMap;
use ChurchCRM\model\ChurchCRM\Map\CanadianGiftSourceTableMap;
use ChurchCRM\model\ChurchCRM\Map\PledgeTableMap;
use ChurchCRM\model\ChurchCRM\Pledge;
use ChurchCRM\model\ChurchCRM\PledgeQuery;
use InvalidArgumentException;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;

class CanadianGiftReviewService
{
    public static function eligibleCents(int $gross, int $advantage, string $description): int
    {
        if ($gross <= 0 || $advantage < 0 || $advantage > $gross) {
            throw new InvalidArgumentException(gettext('An advantage must be between zero and the gross gift amount.'));
        }
        $maximum = intdiv($gross, 5) * 4 + intdiv(($gross % 5) * 4, 5);
        if ($advantage > $maximum) {
            throw new InvalidArgumentException(gettext('An advantage exceeds 80% of its gift. Seek external advice before receipting this gift.'));
        }
        if ($advantage > 0 && trim($description) === '') {
            throw new InvalidArgumentException(gettext('Enter a description for every nonzero advantage.'));
        }

        return $gross - $advantage;
    }

    /** @param array<int, Pledge> $payments */
    public static function groupGross(array $payments, string $received): int
    {
        $gross = 0;
        foreach ($payments as $payment) {
            if ($payment->isGiftInKind() || $payment->getDate('Y-m-d') !== $received) {
                throw new InvalidArgumentException(gettext('A gift group must contain only monetary payments received on the same date.'));
            }
            $cents = GivingStatementService::cents($payment->getAmount());
            if ($cents <= 0) {
                throw new InvalidArgumentException(gettext('A payment is zero or negative.'));
            }
            $gross += $cents;
        }

        return $gross;
    }

    /** @param list<array> $gifts */
    public static function totals(array $gifts): array
    {
        return [
            'gross_cents' => array_sum(array_column($gifts, 'gross_cents')),
            'advantage_cents' => array_sum(array_column($gifts, 'advantage_cents')),
            'eligible_cents' => array_sum(array_column($gifts, 'eligible_cents')),
        ];
    }

    /** @return list<Pledge> */
    public static function payments(int $familyId, int $year, ?ConnectionInterface $con = null): array
    {
        $query = PledgeQuery::create()->filterForCanadianGiftReview($year, [$familyId])->orderById();
        if ($con !== null) {
            PledgeTableMap::clearInstancePool();
            $query->lockForUpdate();
        }

        return iterator_to_array($query->find($con));
    }

    /**
     * Only unchanged groups with complete source coverage can contribute to a receipt.
     *
     * @param list<Pledge> $payments
     */
    public static function reviewed(int $familyId, int $year, array $payments, ?ConnectionInterface $con = null): array
    {
        return self::reviewedFamilies($year, [$familyId => $payments], $con)[$familyId];
    }

    /**
     * @param array<int, list<Pledge>> $paymentsByFamily
     * @return array<int, array>
     */
    public static function reviewedFamilies(int $year, array $paymentsByFamily, ?ConnectionInterface $con = null): array
    {
        $reviewQuery = CanadianGiftReviewQuery::create()->filterByFamilyId(array_keys($paymentsByFamily))->filterByYear($year)->orderById();
        $sourceQuery = CanadianGiftSourceQuery::create()->orderByPaymentId();
        if ($con !== null) {
            CanadianGiftReviewTableMap::clearInstancePool();
            CanadianGiftSourceTableMap::clearInstancePool();
            $reviewQuery->lockForUpdate();
            $sourceQuery->lockForUpdate();
        }
        $reviews = $reviewQuery->find($con);
        $byFamily = [];
        foreach ($reviews as $review) {
            $byFamily[(int) $review->getFamilyId()][] = $review;
        }
        $byGift = [];
        foreach ($sourceQuery->filterByGiftId($reviews->getPrimaryKeys(false))->find($con) as $source) {
            $byGift[$source->getGiftId()][] = $source;
        }
        $result = [];
        foreach ($paymentsByFamily as $familyId => $payments) {
            $result[$familyId] = self::evaluate($familyId, $payments, $byFamily[$familyId] ?? [], $byGift);
        }

        return $result;
    }

    /**
     * @param list<Pledge> $payments
     * @param list<CanadianGiftReview> $reviews
     * @param array<int, list<CanadianGiftSource>> $byGift
     */
    private static function evaluate(int $familyId, array $payments, array $reviews, array $byGift): array
    {
        $current = [];
        foreach ($payments as $payment) {
            $current[(int) $payment->getId()] = $payment;
        }
        $gifts = [];
        $covered = [];
        $unknown = false;
        foreach ($reviews as $review) {
            $rows = [];
            foreach ($byGift[$review->getId()] ?? [] as $source) {
                $payment = $current[$source->getPaymentId()] ?? null;
                if ($payment === null || self::fingerprint($payment) !== $source->getFingerprint()) {
                    continue 2;
                }
                $rows[(int) $payment->getId()] = GivingStatementService::cents($payment->getAmount());
            }
            if ($rows === [] || array_sum($rows) !== (int) $review->getGrossCents()) {
                continue;
            }
            $advantage = $review->getAdvantageCents();
            $description = $review->getDescription();
            $eligible = $advantage === null ? null : self::eligibleCents((int) $review->getGrossCents(), (int) $advantage, $description);
            $unknown = $unknown || $advantage === null;
            $covered += $rows;
            $gifts[] = [
                'id' => (int) $review->getId(),
                'family_id' => $familyId,
                'received_on' => $review->getReceivedOn('Y-m-d'),
                'gross_cents' => (int) $review->getGrossCents(),
                'advantage_cents' => $advantage === null ? null : (int) $advantage,
                'eligible_cents' => $eligible,
                'description' => $description,
                'evidence' => $review->getEvidence(),
                'verified_by' => (int) $review->getVerifiedBy(),
                'verified_at' => $review->getVerifiedAt(DATE_ATOM),
                'source_cents' => $rows,
            ];
        }

        $problems = [];
        if (count($covered) !== count($current)) {
            foreach (array_diff_key($current, $covered) as $payment) {
                if (self::hasLegacyCandidate($payment)) {
                    $problems[] = gettext('A non-deductible amount needs Canadian gift review.');
                    break;
                }
            }
            $problems[] = gettext('Review the gift groups and advantages for every payment. Changed payments must be reviewed again.');
        }
        if ($unknown) {
            $problems[] = gettext('A gift has an unknown advantage. Confirm its value before issuing a receipt.');
        }
        if ($payments !== [] && $problems === [] && self::totals($gifts)['eligible_cents'] <= 0) {
            $problems[] = gettext('A receipt must have a positive eligible amount.');
        }

        return ['gifts' => $gifts, 'problems' => $problems, 'can_confirm_separate_zero' => !array_any($reviews,
                static fn (CanadianGiftReview $review): bool => $review->getAdvantageCents() === null || (int) $review->getAdvantageCents() !== 0),
            'token' => hash('sha256', self::sourceToken($payments) . ':' . implode(',', array_map(static fn (CanadianGiftReview $review): int => (int) $review->getId(), $reviews)))];
    }

    public static function fingerprint(Pledge $payment): string
    {
        return hash('sha256', json_encode([
            $payment->getId(), $payment->getFamId(), $payment->getPerId(), self::decimalKey($payment->getAmount()),
            self::decimalKey($payment->getNondeductible()), $payment->getDate('Y-m-d'), $payment->getMethod(),
            $payment->getFundId(), $payment->getGroupKey(), $payment->getCheckNo(), $payment->getDepId(),
            $payment->getProblem(), $payment->getComment(), $payment->getTransferReference(),
        ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    private static function decimalKey(?string $value): ?string
    {
        return $value !== null && str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }

    /** @param list<Pledge> $payments */
    public static function sourceToken(array $payments): string
    {
        $fingerprints = [];
        foreach ($payments as $payment) {
            $fingerprints[(int) $payment->getId()] = self::fingerprint($payment);
        }
        ksort($fingerprints);

        return hash('sha256', implode('', $fingerprints));
    }

    /**
     * Forms use the first selected payment as the label for a gift. Group keys
     * from the ledger are shown as hints and never assign rows automatically.
     *
     * @param list<Pledge> $payments
     */
    public static function groups(array $payments, array $assignments): array
    {
        $groups = [];
        foreach ($payments as $payment) {
            $id = (int) $payment->getId();
            $anchor = filter_var($assignments[$id] ?? null, FILTER_VALIDATE_INT);
            if ($anchor === false || !isset($assignments[$anchor]) || (int) $assignments[$anchor] !== $anchor || $anchor < 1) {
                throw new InvalidArgumentException(gettext('Assign each payment to a gift led by one of its own payments.'));
            }
            $groups[$anchor][$id] = $payment;
        }
        foreach ($groups as $anchor => $rows) {
            if (!isset($rows[$anchor])) {
                throw new InvalidArgumentException(gettext('Assign each payment to a gift led by one of its own payments.'));
            }
        }

        return $groups;
    }

    public static function save(int $familyId, int $year, string $token, array $assignments, array $details, bool $confirmSeparateZero = false): void
    {
        $con = Propel::getWriteConnection(PledgeTableMap::DATABASE_NAME);
        $con->transaction(static function () use ($con, $familyId, $year, $token, $assignments, $details, $confirmSeparateZero): void {
            PersonDeletionService::lockFamily($familyId, $con);
            $actor = FinanceAuditService::currentActorId();
            FinanceAuditService::lockActor($actor, $con);
            $payments = self::payments($familyId, $year, $con);
            $review = self::reviewed($familyId, $year, $payments, $con);
            if ($payments === [] || $review['token'] !== $token) {
                throw new InvalidArgumentException(gettext('The payments changed. Review the current payments before saving.'));
            }
            if ($confirmSeparateZero) {
                if (!$review['can_confirm_separate_zero']) {
                    throw new InvalidArgumentException(gettext('Use the gift editor to update an existing review.'));
                }
                foreach ($payments as $payment) {
                    if (self::hasLegacyCandidate($payment)) {
                        throw new InvalidArgumentException(gettext('A non-deductible amount needs Canadian gift review.'));
                    }
                    $id = (int) $payment->getId();
                    $assignments[$id] = $id;
                    $details[$id] = ['state' => 'none'];
                }
            }
            $groups = self::groups($payments, $assignments);
            $giftReviews = [];
            $now = new \DateTimeImmutable();
            foreach ($groups as $anchor => $rows) {
                $received = $rows[$anchor]->getDate('Y-m-d');
                $gross = self::groupGross($rows, $received);
                $fields = is_array($details[$anchor] ?? null) ? $details[$anchor] : [];
                $state = $fields['state'] ?? '';
                $description = self::text($fields['description'] ?? '');
                $evidence = self::text($fields['evidence'] ?? '');
                $advantage = match ($state) {
                    'unknown' => null,
                    'none' => 0,
                    'known' => GivingStatementService::cents($fields['amount'] ?? ''),
                    default => throw new InvalidArgumentException(gettext('Choose the advantage status for every gift.')),
                };
                if ($state === 'known' && $advantage === 0) {
                    throw new InvalidArgumentException(gettext('Choose the no-advantage option to confirm zero.'));
                }
                if ($advantage !== null) {
                    self::eligibleCents($gross, $advantage, $description);
                }
                if (($state === 'known' || ($state === 'none' && array_any($rows, self::hasLegacyCandidate(...)))) && $evidence === '') {
                    throw new InvalidArgumentException(gettext('Enter evidence for the advantage amount or explain why the ledger amount does not apply.'));
                }
                $giftReviews[$anchor] = (new CanadianGiftReview())->setFamilyId($familyId)->setYear($year)
                    ->setReceivedOn($received)->setGrossCents($gross)->setAdvantageCents($advantage)
                    ->setDescription($state === 'none' ? '' : $description)->setEvidence($evidence)
                    ->setVerifiedBy($actor)->setVerifiedAt($now);
            }

            CanadianGiftReviewQuery::create()->filterByFamilyId($familyId)->filterByYear($year)->delete($con);
            // Rows moved to a new family or year invalidate their former group's coverage.
            CanadianGiftSourceQuery::create()->filterByPaymentId(array_map(static fn (Pledge $payment): int => (int) $payment->getId(), $payments))->delete($con);
            foreach ($groups as $anchor => $rows) {
                $gift = $giftReviews[$anchor];
                $gift->save($con);
                foreach ($rows as $id => $payment) {
                    (new CanadianGiftSource())->setPaymentId($id)->setGiftId($gift->getId())
                        ->setFingerprint(self::fingerprint($payment))->save($con);
                }
            }
        });
    }

    private static function hasLegacyCandidate(Pledge $payment): bool
    {
        return trim((string) $payment->getNondeductible(), '-0.') !== '';
    }

    private static function text(mixed $value): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > 500) {
            throw new InvalidArgumentException(gettext('Gift review text must be 500 characters or fewer.'));
        }

        return trim($value);
    }
}
