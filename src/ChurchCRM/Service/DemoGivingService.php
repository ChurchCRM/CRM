<?php

namespace ChurchCRM\Service;

use ChurchCRM\dto\PledgeGroupInput;
use ChurchCRM\model\ChurchCRM\Deposit;
use ChurchCRM\model\ChurchCRM\DepositQuery;
use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\Pledge;
use ChurchCRM\model\ChurchCRM\PledgeQuery;
use ChurchCRM\Utils\FiscalYearUtils;
use DateTimeImmutable;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Connection\ConnectionInterface;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;

/**
 * Demo gifts are historical: the writer records and audits them but runs no giving hooks.
 * A family that already has a pledge for a year or a payment on a Sunday keeps it, so a reload adds nothing.
 */
final readonly class DemoGivingService
{
    public const string GENERAL_FUND = 'General Fund';
    private const string OFFERING = 'Demo Sunday offering';
    private const array ADDITIONAL_FUNDS = ['Missions & Outreach' => 30, 'Building Fund' => 24, 'Benevolence' => 18, 'Youth Ministry' => 10];
    /** Percent of a monthly amount given each time. */
    private const array GIFT_SHARE = ['Weekly' => 23, 'Biweekly' => 46, 'Monthly' => 100];
    /** A Sunday: bi-weekly givers alternate on the weeks counted from it. */
    private const string FORTNIGHT_START = '2000-01-02';

    public function __construct(private PledgeWriter $writer)
    {
    }

    /**
     * @param array<int, Family> $families
     * @param array<string, int> $funds
     * @return array{pledges: int, deposits: int, payments: int}
     */
    public function import(array $families, array $funds, DateTimeImmutable $today, ConnectionInterface $con): array
    {
        $missingFunds = array_diff([self::GENERAL_FUND, ...array_keys(self::ADDITIONAL_FUNDS)], array_keys($funds));
        if ($missingFunds !== []) {
            throw new RuntimeException('Missing demo donation funds: ' . implode(', ', $missingFunds));
        }

        $currentYear = FiscalYearUtils::getFiscalYearIdForDate($today->format('Y-m-d'));
        $years = range($currentYear - 2, $currentYear);
        $households = $this->givingHouseholds($families, $funds);
        $personNumbers = EnvelopeService::personEnvelopesEnabled()
            ? PersonQuery::create()->select('Envelope')->distinct()->find($con)->getData()
            : [];
        $usedEnvelopes = EnvelopeService::reservedEnvelopeNumbers(
            FamilyQuery::create()->select('Envelope')->distinct()->find($con)->getData(),
            $personNumbers,
            EnvelopeService::personEnvelopesEnabled(),
        );
        $nextEnvelope = 100;
        foreach ($households as $household) {
            $family = $household['family'];
            if ((int) $family->getEnvelope() <= 0) {
                while (isset($usedEnvelopes[$nextEnvelope])) {
                    $nextEnvelope++;
                }
                $family->setEnvelope($nextEnvelope)->save($con);
                $usedEnvelopes[$nextEnvelope++] = true;
            }
        }

        $pledged = [];
        $rows = PledgeQuery::create()
            ->filterByPledgeOrPayment(Pledge::TYPE_PLEDGE)
            ->filterByFyId($years)
            ->filterByFamId(array_map(static fn (array $household): int => (int) $household['family']->getId(), $households))
            ->select(['FamId', 'FyId'])
            ->distinct()
            ->find($con);
        foreach ($rows as $row) {
            $pledged[$row['FamId'] . '|' . $row['FyId']] = true;
        }

        $deposits = [];
        foreach (DepositQuery::create()->filterByComment(self::OFFERING)->find($con) as $deposit) {
            $deposits[$deposit->getDate('Y-m-d')] = $deposit;
        }
        $counts = ['pledges' => 0, 'deposits' => 0, 'payments' => 0];
        $latestSunday = $today->modify('Sunday this week');
        if ($latestSunday > $today) {
            $latestSunday = $latestSunday->modify('-1 week');
        }
        foreach ($years as $year) {
            $period = FiscalYearUtils::getFiscalYearDatesById($year);
            $start = new DateTimeImmutable($period['startDate'], $today->getTimezone());
            $end = new DateTimeImmutable($period['endDate'], $today->getTimezone());
            $firstSunday = $start->modify('Sunday');
            $lastSunday = $end->modify('Sunday');
            if ($lastSunday > $end) {
                $lastSunday = $lastSunday->modify('-1 week');
            }
            $commitments = [
                'Weekly' => [$firstSunday->format('Y-m-d'), $lastSunday->format('Y-m-d')],
                'Monthly' => [$period['startDate'], $end->modify('first day of this month')->format('Y-m-d')],
            ];
            $installments = [];
            foreach ($commitments as $schedule => [$first, $last]) {
                $installments[$schedule] = PledgeCommitmentService::installmentCount($schedule, $first, $last, $year);
            }

            $pledges = [];
            foreach ($households as $key => &$household) {
                $schedule = $household['schedule'];
                $factor = self::random("$key|$year")->getInt(90, 115);
                $household['installments'] = array_map(
                    static fn (int $cents): int => (int) round($cents * $factor / 100),
                    $household['amounts'],
                );
                $familyId = (int) $household['family']->getId();
                if (isset($pledged["$familyId|$year"])) {
                    continue;
                }
                // The pledge schedules have no bi-weekly choice: those households pledge a yearly total.
                $commitment = $commitments[$schedule] ?? null;
                $allocations = [];
                foreach ($household['installments'] as $fund => $cents) {
                    $allocations[] = $commitment === null
                        ? self::allocation($fund, $cents * 26)
                        : self::allocation($fund, $cents * $installments[$schedule], $cents);
                }
                $pledges[] = new PledgeGroupInput(
                    type: Pledge::TYPE_PLEDGE,
                    familyId: $familyId,
                    date: $period['startDate'],
                    funds: $allocations,
                    fyId: $year,
                    method: $household['method'],
                    schedule: $commitment === null ? 'Other' : $schedule,
                    firstInstallment: $commitment[0] ?? null,
                    lastInstallment: $commitment[1] ?? null,
                );
            }
            unset($household);
            $counts['pledges'] += $this->writer->createHistorical($pledges);

            for ($day = $firstSunday; $day <= $end && $day <= $latestSunday; $day = $day->modify('+1 week')) {
                $date = $day->format('Y-m-d');
                $week = intdiv((int) $day->format('j') - 1, 7) + 1;
                $fortnight = intdiv((int) $day->diff(new DateTimeImmutable(self::FORTNIGHT_START))->days, 7) % 2;
                $deposit = $deposits[$date] ?? null;
                $offerings = [];
                foreach ($households as $key => $household) {
                    if ($household['schedule'] === 'Monthly' && $household['week'] !== $week
                        || $household['schedule'] === 'Biweekly' && $household['week'] % 2 !== $fortnight) {
                        continue;
                    }
                    $random = self::random("$key|$date");
                    if ($random->getInt(1, 100) > 5) {
                        $offerings[(int) $household['family']->getId()] = [$household, $random, $key];
                    }
                }

                $existingDepositId = $this->removeRecordedOfferings($offerings, $date, $year, $con);
                if ($deposit === null && $existingDepositId !== null) {
                    $previous = DepositQuery::create()->findPk($existingDepositId, $con);
                    if ($previous?->getDate('Y-m-d') === $date) {
                        $deposit = $previous;
                    }
                }
                if ($deposit === null && $offerings !== []) {
                    $deposit = new Deposit();
                    $deposit->setDate($date)->setComment(self::OFFERING)->setType('Bank')->setClosed($day < $latestSunday)->save($con);
                    $counts['deposits']++;
                }
                $payments = [];
                foreach ($offerings as [$household, $random]) {
                    $payments[] = self::offering($household, $deposit, $year, $date, $random);
                }
                $counts['payments'] += $this->writer->createHistorical($payments);
                if ($deposit !== null && $day < $latestSunday && !$deposit->getClosed()) {
                    $deposit->setClosed(true)->save($con);
                }
            }
        }

        return $counts;
    }

    /**
     * Any payment by the family on that Sunday replaces its demo offering. Only a payment under the group key
     * the earlier importer generated is known to be demo data, so only it lends its deposit or has its fiscal year corrected.
     * That key, and the writer's group key, which ends with the family and fund and the Sunday the payment was
     * recorded for, identify the offering after Finance corrects its date.
     */
    private function removeRecordedOfferings(array &$offerings, string $date, int $year, ConnectionInterface $con): ?int
    {
        if ($offerings === []) {
            return null;
        }
        $generatedKeys = [];
        foreach ($offerings as $familyId => [, , $key]) {
            $generatedKeys[$familyId] = hash('sha256', "demo payment|$key|$date");
        }

        $existingDepositId = null;
        $otherYear = [];
        $rows = PledgeQuery::create()
            ->filterByPledgeOrPayment(Pledge::TYPE_PAYMENT)
            ->filterByDate($date)
            ->filterByFamId(array_keys($offerings))
            ->select(['FamId', 'GroupKey', 'DepId', 'FyId'])
            ->distinct()
            ->find($con);
        foreach ($rows as $row) {
            unset($offerings[(int) $row['FamId']]);
            if ($row['GroupKey'] !== $generatedKeys[(int) $row['FamId']]) {
                continue;
            }
            if ((int) $row['DepId'] > 0) {
                $existingDepositId ??= (int) $row['DepId'];
            }
            if ((int) $row['FyId'] !== $year) {
                $otherYear[] = $row['GroupKey'];
            }
        }
        $families = array_flip($generatedKeys);
        $movedYears = [];
        $moved = PledgeQuery::create()
            ->filterByPledgeOrPayment(Pledge::TYPE_PAYMENT)
            ->filterByGroupKey(array_values($generatedKeys))
            ->select(['GroupKey', 'Date', 'FyId'])
            ->distinct()
            ->find($con);
        foreach ($moved as $row) {
            unset($offerings[$families[$row['GroupKey']]]);
            $fiscalYear = FiscalYearUtils::getFiscalYearIdForDate(substr((string) $row['Date'], 0, 10));
            if ((int) $row['FyId'] !== $fiscalYear) {
                $movedYears[$fiscalYear][] = $row['GroupKey'];
            }
        }
        foreach ($movedYears as $fiscalYear => $groupKeys) {
            PledgeQuery::create()->filterByGroupKey($groupKeys)->filterByPledgeOrPayment(Pledge::TYPE_PAYMENT)->update(['FyId' => $fiscalYear], $con);
        }
        if ($offerings !== []) {
            $written = PledgeQuery::create()
                ->filterByPledgeOrPayment(Pledge::TYPE_PAYMENT)
                ->filterByFamId(array_keys($offerings))
                ->filterByGroupKey('%|' . $date, Criteria::LIKE)
                ->select(['FamId', 'GroupKey'])
                ->distinct()
                ->find($con);
            foreach ($written as $row) {
                $parts = explode('|', $row['GroupKey']);
                if (count($parts) >= 5 && $parts[count($parts) - 3] === (string) $row['FamId']) {
                    unset($offerings[(int) $row['FamId']]);
                }
            }
        }
        if ($otherYear !== []) {
            PledgeQuery::create()->filterByGroupKey($otherYear)->filterByPledgeOrPayment(Pledge::TYPE_PAYMENT)->update(['FyId' => $year], $con);
        }

        return $existingDepositId;
    }

    /**
     * @param Family[] $families
     * @param array<string, int> $funds
     */
    private function givingHouseholds(array $families, array $funds): array
    {
        $households = [];
        foreach ($families as $family) {
            if ($family->getDateDeactivated() !== null) {
                continue;
            }

            // Demo addresses identify households even when database IDs differ between imports.
            $key = hash('sha256', implode('|', [$family->getName(), $family->getAddress1(), $family->getAddress2(), $family->getZip()]));
            $random = self::random($key);
            if ($random->getInt(1, 100) > 78) {
                continue;
            }
            $pick = $random->getInt(1, 100);
            $schedule = $pick <= 40 ? 'Weekly' : ($pick <= 65 ? 'Biweekly' : 'Monthly');
            $monthlyDollars = $random->getInt(1, 10) === 1 ? $random->getInt(400, 900) : $random->getInt(45, 350);
            $cents = $monthlyDollars * self::GIFT_SHARE[$schedule];
            $amounts = [$funds[self::GENERAL_FUND] => $cents];
            foreach (self::ADDITIONAL_FUNDS as $fund => $chance) {
                if ($random->getInt(1, 100) <= $chance) {
                    $amounts[$funds[$fund]] = (int) round($cents * $random->getInt(8, 32) / 100);
                }
            }

            $households[$key] = [
                'family' => $family,
                'schedule' => $schedule,
                'week' => $random->getInt(1, 4),
                'method' => $schedule !== 'Monthly' && $random->getInt(1, 100) <= 34 ? 'CASH' : 'CHECK',
                'amounts' => $amounts,
            ];
        }

        return $households;
    }

    /**
     * @param array<string, mixed> $household
     */
    private static function offering(array $household, Deposit $deposit, int $year, string $date, Randomizer $random): PledgeGroupInput
    {
        $factor = $random->getInt(85, 120);
        $allocations = [];
        foreach ($household['installments'] as $fund => $cents) {
            $allocations[] = self::allocation($fund, (int) round($cents * $factor / 100));
        }
        return new PledgeGroupInput(
            type: Pledge::TYPE_PAYMENT,
            familyId: (int) $household['family']->getId(),
            date: $date,
            funds: $allocations,
            fyId: $year,
            method: $household['method'],
            depositId: (int) $deposit->getId(),
        );
    }

    /**
     * @return array{fundId: int, amount: float, nonDeductible: float, comment: string, installmentAmount: ?float}
     */
    private static function allocation(int $fundId, int $cents, ?int $installmentCents = null): array
    {
        return [
            'fundId' => $fundId,
            'amount' => $cents / 100,
            'nonDeductible' => 0.0,
            'comment' => '',
            'installmentAmount' => $installmentCents === null ? null : $installmentCents / 100,
        ];
    }

    private static function random(string $key): Randomizer
    {
        return new Randomizer(new Mt19937((int) hexdec(substr(hash('sha256', '12122|' . $key), 0, 8))));
    }
}
