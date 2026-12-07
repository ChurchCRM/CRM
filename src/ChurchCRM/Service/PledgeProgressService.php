<?php

namespace ChurchCRM\Service;

use ChurchCRM\model\ChurchCRM\Pledge;
use ChurchCRM\model\ChurchCRM\PledgeQuery;
use Propel\Runtime\ActiveQuery\Criteria;

/**
 * Pledged, given and remaining per owner, fund and fiscal year (A37, D21, F17),
 * for the Member Portal and the staff pages alike.
 *
 * The owner of a pledge is the person it is credited to, or the household
 * when it is credited to the family as a whole. Given counts recorded payments
 * in the same fund and fiscal year:
 * - toward a person's pledge, the payments credited to that person;
 * - toward a household pledge, the family's other payments: those to the
 *   family as a whole and those of members with no pledge of their own for
 *   that fund and year.
 * Each payment counts toward one pledge at most (I13).
 */
final class PledgeProgressService
{
    /**
     * @param bool $currentRead read the latest committed rows and hold shared locks on them,
     *                          for a check inside a write transaction that must see every gift
     */
    public function __construct(private readonly bool $currentRead = false)
    {
    }

    /**
     * @param iterable<Pledge> $pledgeRows the pledges to report on
     *
     * @return array<string, array{
     *   key: string, owner: string, personId: ?int, familyId: ?int, fundId: int, fyId: int,
     *   pledged: float, given: float, remaining: float, pledges: Pledge[], payments: Pledge[]
     * }> keyed by "{owner}|{fundId}|{fyId}", in the order the pledges came
     */
    public function progress(iterable $pledgeRows): array
    {
        $lines = [];
        $funds = [];
        $years = [];
        $families = [];
        $people = [];
        foreach ($pledgeRows as $row) {
            $owner = self::ownerOf($row);
            if ($owner === null) {
                continue;
            }
            $key = self::key($owner, (int) $row->getFundId(), (int) $row->getFyId());
            $lines[$key] ??= [
                'key'       => $key,
                'owner'     => $owner,
                'personId'  => $row->getPerId() === null ? null : (int) $row->getPerId(),
                'familyId'  => $row->getFamId() === null ? null : (int) $row->getFamId(),
                'fundId'    => (int) $row->getFundId(),
                'fyId'      => (int) $row->getFyId(),
                'pledged'   => 0.0,
                'given'     => 0.0,
                'remaining' => 0.0,
                'pledges'   => [],
                'payments'  => [],
            ];
            $lines[$key]['pledged'] += (float) $row->getAmount();
            $lines[$key]['pledges'][] = $row;
            $funds[(int) $row->getFundId()] = true;
            $years[(int) $row->getFyId()] = true;
            if ($row->getPerId() !== null) {
                $people[(int) $row->getPerId()] = true;
            } else {
                $families[(int) $row->getFamId()] = true;
            }
        }
        if ($lines === []) {
            return [];
        }

        $payments = $this->candidatePayments(array_keys($families), array_keys($people), array_keys($funds), array_keys($years));
        $givers = [];
        foreach ($payments as $payment) {
            if ($payment->getPerId() !== null) {
                $givers[(int) $payment->getPerId()] = true;
            }
        }
        $ownPledges = $this->peopleWithOwnPledges(array_keys($givers), array_keys($funds), array_keys($years));
        foreach ($lines as $key => $line) {
            if ($line['personId'] !== null) {
                $ownPledges[$key] = true;
            }
        }
        foreach ($payments as $payment) {
            $fundId = (int) $payment->getFundId();
            $fyId = (int) $payment->getFyId();
            $personId = $payment->getPerId() === null ? null : (int) $payment->getPerId();

            if ($personId !== null && isset($ownPledges[self::key('person-' . $personId, $fundId, $fyId)])) {
                $key = self::key('person-' . $personId, $fundId, $fyId);
            } elseif ($payment->getFamId() !== null) {
                $key = self::key('household-' . $payment->getFamId(), $fundId, $fyId);
            } else {
                continue;
            }
            if (isset($lines[$key])) {
                $lines[$key]['given'] += (float) $payment->getAmount();
                $lines[$key]['payments'][] = $payment;
            }
        }

        foreach ($lines as &$line) {
            $line['remaining'] = max(0.0, round($line['pledged'] - $line['given'], 2));
        }

        return $lines;
    }

    /**
     * Pledged and given per person, fund and fiscal year, from the rows credited
     * to a person. A person's pledge has its progress(); a person who gave with no
     * pledge of their own has a line with what they gave, which a household
     * pledge counts (D21).
     *
     * @param iterable<Pledge> $rows pledges and payments; rows credited to no person are skipped
     *
     * @return array<string, array{
     *   key: string, owner: string, personId: int, familyId: ?int, fundId: int, fyId: int,
     *   pledged: float, given: float, remaining: float, pledges: Pledge[], payments: Pledge[]
     * }> keyed like progress()
     */
    public function personProgress(iterable $rows): array
    {
        $pledges = [];
        $payments = [];
        foreach ($rows as $row) {
            if ($row->getPerId() === null) {
                continue;
            }
            if ($row->getPledgeOrPayment() === Pledge::TYPE_PLEDGE) {
                $pledges[] = $row;
            } else {
                $payments[] = $row;
            }
        }

        $lines = $this->progress($pledges);
        foreach ($payments as $payment) {
            $key = self::key((string) self::ownerOf($payment), (int) $payment->getFundId(), (int) $payment->getFyId());
            if (isset($lines[$key]) && $lines[$key]['pledges'] !== []) {
                continue;
            }
            $lines[$key] ??= [
                'key'       => $key,
                'owner'     => (string) self::ownerOf($payment),
                'personId'  => (int) $payment->getPerId(),
                'familyId'  => $payment->getFamId() === null ? null : (int) $payment->getFamId(),
                'fundId'    => (int) $payment->getFundId(),
                'fyId'      => (int) $payment->getFyId(),
                'pledged'   => 0.0,
                'given'     => 0.0,
                'remaining' => 0.0,
                'pledges'   => [],
                'payments'  => [],
            ];
            $lines[$key]['given'] += (float) $payment->getAmount();
            $lines[$key]['payments'][] = $payment;
        }

        return $lines;
    }

    public static function ownerOf(Pledge $row): ?string
    {
        if ($row->getPerId() !== null) {
            return 'person-' . $row->getPerId();
        }

        return $row->getFamId() === null ? null : 'household-' . $row->getFamId();
    }

    private static function key(string $owner, int $fundId, int $fyId): string
    {
        return $owner . '|' . $fundId . '|' . $fyId;
    }

    /**
     * Owner keys of every giver with a pledge of their own, whether or not it is reported
     * and whichever family it is recorded to, so a household line never counts a payment
     * that belongs to a member's pledge.
     *
     * @param int[] $personIds the people the payments are credited to
     *
     * @return array<string, true>
     */
    private function peopleWithOwnPledges(array $personIds, array $fundIds, array $fyIds): array
    {
        if ($personIds === []) {
            return [];
        }
        $memberPledges = PledgeQuery::create()
            ->filterByPledgeOrPayment(Pledge::TYPE_PLEDGE)
            ->filterByPerId($personIds, Criteria::IN)
            ->filterByFundId($fundIds, Criteria::IN)
            ->filterByFyId($fyIds, Criteria::IN);
        if ($this->currentRead) {
            $memberPledges->lockForShare();
        }
        $memberPledges = $memberPledges->find();
        $owners = [];
        foreach ($memberPledges as $row) {
            $owners[self::key('person-' . $row->getPerId(), (int) $row->getFundId(), (int) $row->getFyId())] = true;
        }

        return $owners;
    }

    /**
     * @return iterable<Pledge>
     */
    private function candidatePayments(array $familyIds, array $personIds, array $fundIds, array $fyIds): iterable
    {
        $query = PledgeQuery::create()
            ->filterByPledgeOrPayment(Pledge::TYPE_PAYMENT)
            ->filterByFundId($fundIds, Criteria::IN)
            ->filterByFyId($fyIds, Criteria::IN);
        if ($familyIds !== [] && $personIds !== []) {
            $query->filterByFamId($familyIds, Criteria::IN)->_or()->filterByPerId($personIds, Criteria::IN);
        } elseif ($familyIds !== []) {
            $query->filterByFamId($familyIds, Criteria::IN);
        } else {
            $query->filterByPerId($personIds, Criteria::IN);
        }

        if ($this->currentRead) {
            $query->lockForShare();
        }

        return $query->orderByDate()->orderById()->find();
    }
}
