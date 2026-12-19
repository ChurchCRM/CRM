<?php

namespace ChurchCRM\Service;

use ChurchCRM\model\ChurchCRM\Deposit;
use ChurchCRM\model\ChurchCRM\DepositQuery;
use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\Pledge;
use ChurchCRM\model\ChurchCRM\PledgeQuery;
use ChurchCRM\Utils\FiscalYearUtils;
use DateTimeImmutable;
use Propel\Runtime\Connection\ConnectionInterface;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;

final class DemoGivingService
{
    public const GENERAL_FUND = 'General Fund';
    private const OFFERING = 'Demo Sunday offering';
    private const ADDITIONAL_FUNDS = ['Missions & Outreach' => 30, 'Building Fund' => 24, 'Benevolence' => 18, 'Youth Ministry' => 10];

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
        $groupKeys = [];
        $allKeys = [];
        foreach ($years as $year) {
            foreach (array_keys($households) as $key) {
                $groupKeys[$year][$key] = hash('sha256', "demo pledge|$key|$year");
                $allKeys[] = $groupKeys[$year][$key];
            }
        }

        $existing = [];
        foreach (PledgeQuery::create()->filterByGroupKey($allKeys)->select(['GroupKey', 'FamId'])->distinct()->find($con) as $row) {
            $existing[$row['GroupKey']] = (int) $row['FamId'];
        }
        $existingFamilies = FamilyQuery::create()->findPks(array_unique(array_values($existing)), $con)->toKeyIndex('Id');
        $personNumbers = EnvelopeService::personEnvelopesEnabled()
            ? PersonQuery::create()->select('Envelope')->distinct()->find($con)->getData()
            : [];
        $usedEnvelopes = EnvelopeService::reservedEnvelopeNumbers(
            FamilyQuery::create()->select('Envelope')->distinct()->find($con)->getData(),
            $personNumbers,
            EnvelopeService::personEnvelopesEnabled(),
        );
        $nextEnvelope = 100;
        foreach ($households as $key => $household) {
            $family = $household['family'];
            foreach ($years as $year) {
                $owner = $existing[$groupKeys[$year][$key]] ?? null;
                if (isset($existingFamilies[$owner])) {
                    $family = $existingFamilies[$owner];
                    break;
                }
            }
            if ($family->getDateDeactivated() !== null) {
                unset($households[$key]);
                continue;
            }
            $households[$key]['family'] = $family;

            if ((int) $family->getEnvelope() <= 0) {
                while (isset($usedEnvelopes[$nextEnvelope])) {
                    $nextEnvelope++;
                }
                $family->setEnvelope($nextEnvelope)->save($con);
                $usedEnvelopes[$nextEnvelope++] = true;
            }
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

            foreach ($households as $key => &$household) {
                $groupKey = $groupKeys[$year][$key];
                $schedule = $household['schedule'];
                $factor = self::random("$key|$year")->getInt(90, 115);
                $household['installments'] = array_map(
                    static fn (int $cents): int => (int) round($cents * $factor / 100),
                    $household['amounts'],
                );
                if (isset($existing[$groupKey])) {
                    continue;
                }
                foreach ($household['installments'] as $fund => $cents) {
                    (new Pledge())
                        ->setFamId($household['family']->getId())
                        ->setFundId($fund)
                        ->setFyId($year)
                        ->setDate($period['startDate'])
                        ->setPledgeOrPayment('Pledge')
                        ->setGroupKey($groupKey)
                        ->setSchedule($schedule)
                        ->setMethod($household['method'])
                        ->setFirstInstallment($commitments[$schedule][0])
                        ->setLastInstallment($commitments[$schedule][1])
                        ->setInstallmentAmount($cents / 100)
                        ->setAmount($cents * $installments[$schedule] / 100)
                        ->setNondeductible(0)
                        ->save($con);
                    $counts['pledges']++;
                }
            }
            unset($household);

            for ($day = $firstSunday; $day <= $end && $day <= $latestSunday; $day = $day->modify('+1 week')) {
                $date = $day->format('Y-m-d');
                $week = intdiv((int) $day->format('j') - 1, 7) + 1;
                $deposit = $deposits[$date] ?? null;
                $offerings = [];
                foreach ($households as $key => $household) {
                    if ($household['schedule'] === 'Monthly' && $household['week'] !== $week) {
                        continue;
                    }
                    $groupKey = hash('sha256', "demo payment|$key|$date");
                    $random = self::random("$key|$date");
                    if ($random->getInt(1, 100) > 5) {
                        $offerings[$groupKey] = [$household, $random];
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
                foreach ($offerings as $groupKey => [$household, $random]) {
                    $counts['payments'] += $this->recordOffering($household, $deposit, $groupKey, $year, $date, $random, $con);
                }
                if ($deposit !== null && $day < $latestSunday && !$deposit->getClosed()) {
                    $deposit->setClosed(true)->save($con);
                }
            }
        }

        return $counts;
    }

    private function removeRecordedOfferings(array &$offerings, string $date, int $year, ConnectionInterface $con): ?int
    {
        if ($offerings === []) {
            return null;
        }

        $existingDepositId = null;
        $yearChanges = [];
        $rows = PledgeQuery::create()
            ->filterByGroupKey(array_keys($offerings))
            ->filterByPledgeOrPayment('Payment')
            ->select(['GroupKey', 'DepId', 'Date', 'FyId'])
            ->distinct()
            ->find($con);
        foreach ($rows as $row) {
            unset($offerings[$row['GroupKey']]);
            $paymentDate = $row['Date'];
            if ($paymentDate === $date && (int) $row['DepId'] > 0) {
                $existingDepositId ??= (int) $row['DepId'];
            }
            $paymentYear = $paymentDate === $date ? $year : FiscalYearUtils::getFiscalYearIdForDate($paymentDate ?? '');
            if ((int) $row['FyId'] !== $paymentYear) {
                $yearChanges[$paymentYear][] = $row['GroupKey'];
            }
        }
        foreach ($yearChanges as $paymentYear => $keys) {
            PledgeQuery::create()->filterByGroupKey($keys)->filterByPledgeOrPayment('Payment')->update(['FyId' => $paymentYear], $con);
        }

        return $existingDepositId;
    }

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
            $weekly = $random->getInt(0, 1) === 0;
            $monthlyDollars = $random->getInt(1, 10) === 1 ? $random->getInt(400, 900) : $random->getInt(45, 350);
            $cents = $monthlyDollars * ($weekly ? 25 : 100);
            $amounts = [$funds[self::GENERAL_FUND] => $cents];
            foreach (self::ADDITIONAL_FUNDS as $fund => $chance) {
                if ($random->getInt(1, 100) <= $chance) {
                    $amounts[$funds[$fund]] = (int) round($cents * $random->getInt(8, 32) / 100);
                }
            }

            $households[$key] = [
                'family' => $family,
                'schedule' => $weekly ? 'Weekly' : 'Monthly',
                'week' => $random->getInt(1, 4),
                'method' => $weekly && $random->getInt(1, 100) <= 34 ? 'CASH' : 'CHECK',
                'amounts' => $amounts,
            ];
        }

        return $households;
    }

    private function recordOffering(
        array $household,
        Deposit $deposit,
        string $groupKey,
        int $year,
        string $date,
        Randomizer $random,
        ConnectionInterface $con,
    ): int {
        $factor = $random->getInt(85, 120);
        foreach ($household['installments'] as $fund => $cents) {
            (new Pledge())
                ->setFamId($household['family']->getId())
                ->setFundId($fund)
                ->setFyId($year)
                ->setDate($date)
                ->setPledgeOrPayment('Payment')
                ->setGroupKey($groupKey)
                ->setMethod($household['method'])
                ->setDepId($deposit->getId())
                ->setAmount(round($cents * $factor / 100) / 100)
                ->setNondeductible(0)
                ->save($con);
        }

        return count($household['installments']);
    }

    private static function random(string $key): Randomizer
    {
        return new Randomizer(new Mt19937((int) hexdec(substr(hash('sha256', '12122|' . $key), 0, 8))));
    }
}
