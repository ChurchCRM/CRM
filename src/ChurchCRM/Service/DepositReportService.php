<?php

namespace ChurchCRM\Service;

use ChurchCRM\Bootstrapper;
use ChurchCRM\data\CashDenominations;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\model\ChurchCRM\DepositQuery;
use ChurchCRM\model\ChurchCRM\PledgeQuery;
use ChurchCRM\Utils\CurrencyFormatter;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\InputUtils;

/**
 * Print Deposit: the bank deposit ticket (positioned on the preprinted QuickBooks stock) and the
 * deposit summary. Callers authorize: the Finance routes sit behind FinanceRoleAuthMiddleware.
 */
class DepositReportService
{
    private const int TICKET_VALUE_WIDTH = 40;

    /**
     * @param array<string, mixed> $input
     */
    public static function depositId(array $input): int
    {
        $id = $input['deposit'] ?? '';

        return is_scalar($id) ? InputUtils::filterInt($id) : 0;
    }

    /**
     * Null when the deposit does not exist or holds no payments. Gifts in kind are listed apart
     * and stay out of every total: the bank never receives them.
     */
    public static function report(int $depositId): ?array
    {
        return Bootstrapper::inChurchLocale(static fn (): ?array => self::buildReport($depositId));
    }

    private static function buildReport(int $depositId): ?array
    {
        $deposit = $depositId > 0 ? DepositQuery::create()->findPk($depositId) : null;
        if ($deposit === null) {
            return null;
        }

        $pledges = PledgeQuery::create()
            ->filterByDepId($depositId)
            ->filterByPledgeOrPayment('Payment')
            ->leftJoinWithDonationFund()
            ->leftJoinWithFamily()
            ->orderById()
            ->find();
        if ($pledges->count() === 0) {
            return null;
        }

        $denominations = CashDenominations::forChurch();
        $decimals = $denominations['decimals'];
        $payments = [];
        $totalCents = 0;
        $byMethod = ['CHECK' => 0, 'CASH' => 0, 'TRANSFER' => 0];
        $groups = ['CHECK' => [], 'CASH' => []];
        $byFund = [];
        $giftsInKind = [];
        foreach ($pledges as $pledge) {
            $cents = (int) round(((float) $pledge->getAmount()) * 100);
            $method = (string) $pledge->getMethod();
            $fund = $pledge->getDonationFund();
            $fundName = $fund !== null ? (string) $fund->getName() : gettext('Undesignated');
            $fundId = (int) $pledge->getFundId();
            $family = $pledge->getFamily();
            if ($pledge->isGiftInKind()) {
                $giftsInKind[] = [
                    'date' => DateTimeUtils::formatDate($pledge->getDate('Y-m-d')),
                    'fund' => $fundName,
                    'from' => $family !== null ? $family->getName() : gettext('Anonymous'),
                    'description' => trim((string) $pledge->getComment()),
                    'estimate' => self::money($cents, $decimals),
                ];
                continue;
            }

            $totalCents += $cents;
            $byFund[$fundId]['name'] = $fundName;
            $byFund[$fundId]['cents'] = ($byFund[$fundId]['cents'] ?? 0) + $cents;
            if (isset($byMethod[$method])) {
                $byMethod[$method] += $cents;
            }
            if (isset($groups[$method])) {
                $groupKey = (string) ($pledge->getGroupKey() ?: 'plg' . $pledge->getId());
                $groups[$method][$groupKey] = [
                    'check_no' => (string) $pledge->getCheckNo(),
                    'cents' => ($groups[$method][$groupKey]['cents'] ?? 0) + $cents,
                ];
            }

            $payments[] = [
                'check_no' => (string) $pledge->getCheckNo(),
                'transfer_reference' => $pledge->getTransferReference(),
                'fund' => $fundName,
                'method' => $method === 'TRANSFER' ? gettext('Bank Transfer') : $method,
                'from' => $family !== null ? $family->getName() : gettext('Anonymous'),
                'memo' => (string) $pledge->getComment(),
                'amount' => self::money($cents, $decimals),
            ];
        }

        usort($byFund, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
        $funds = array_map(static fn (array $fund): array => [
            'name' => $fund['name'], 'total' => self::money($fund['cents'], $decimals),
        ], $byFund);

        $otherCents = $totalCents - $byMethod['CHECK'] - $byMethod['CASH'] - $byMethod['TRANSFER'];
        $date = $deposit->getDate('Y-m-d');
        $itemCount = (count($groups['CASH']) > 0 ? 1 : 0) + count($groups['CHECK']);

        return [
            'id' => $deposit->getId(),
            'date' => DateTimeUtils::formatDate($date),
            'comment' => (string) $deposit->getComment(),
            'payments' => $payments,
            'gifts_in_kind' => $giftsInKind,
            'total' => self::money($totalCents, $decimals),
            'checks_count' => count($groups['CHECK']),
            'checks_total' => self::money($byMethod['CHECK'], $decimals),
            'cash_total' => self::money($byMethod['CASH'], $decimals),
            'transfer_total' => $byMethod['TRANSFER'] !== 0 ? self::money($byMethod['TRANSFER'], $decimals) : '',
            'other_total' => $otherCents !== 0 ? self::money($otherCents, $decimals) : '',
            'funds' => $funds,
            'bill_counts' => SystemConfig::getBooleanValue('bDisplayBillCounts'),
            'coins' => array_map(static fn (float $coin): string => CurrencyFormatter::format($coin, $decimals), $denominations['coins']),
            'bills' => array_map(static fn (int $bill): string => CurrencyFormatter::format($bill, 0), $denominations['bills']),
            'ticket' => self::ticket($date, $groups, $byMethod['CASH'], self::money($byMethod['CASH'] + $byMethod['CHECK'], $decimals), $itemCount, $decimals),
        ];
    }

    public static function fileLabel(int $depositId): string
    {
        return 'DepositSlip-' . $depositId . '-' . date(SystemConfig::getValue('sDateFilenameFormat'));
    }

    /**
     * Values placed at fixed millimetre positions on the preprinted QuickBooks deposit ticket,
     * laid out from the sQBDTSettings coordinates. Null when the settings are unusable.
     *
     * @param array{CHECK: array<string, array{check_no: string, cents: int}>, CASH: array<string, array{check_no: string, cents: int}>} $groups
     */
    private static function ticket(string $date, array $groups, int $cashCents, string $totalText, int $itemCount, int $decimals): ?array
    {
        if (SystemConfig::getValue('sDepositSlipType') !== 'QBDT') {
            return null;
        }
        $settings = json_decode((string) SystemConfig::getValue('sQBDTSettings'), true);
        $paths = [
            'date1.x', 'date1.y', 'date2X', 'leftX', 'topY', 'perforationY', 'amountOffsetX', 'titleX',
            'lineItemInterval.x', 'lineItemInterval.y', 'max.x', 'numberOfItems.x', 'numberOfItems.y',
            'subTotal.x', 'subTotal.y', 'topTotal.x', 'topTotal.y',
        ];
        $s = [];
        foreach ($paths as $path) {
            $value = $settings;
            foreach (explode('.', $path) as $key) {
                $value = is_array($value) ? ($value[$key] ?? null) : null;
            }
            if (!is_numeric($value)) {
                return null;
            }
            $s[$path] = (float) $value;
        }

        $items = [];
        $items[] = ['left' => $s['date1.x'], 'top' => $s['date1.y'], 'text' => DateTimeUtils::formatDate($date), 'align' => 'left'];
        if ($cashCents > 0) {
            $items[] = self::rightAligned($s['leftX'] + $s['amountOffsetX'], $s['topY'], self::money($cashCents, $decimals));
        }

        // The first column of the top row holds the cash line, so checks start in the second column.
        $x = $s['leftX'] + $s['lineItemInterval.x'];
        $y = $s['topY'];
        foreach ($groups['CHECK'] as $check) {
            $items[] = self::rightAligned($x, $y, $check['check_no']);
            $items[] = self::rightAligned($x + $s['amountOffsetX'], $y, self::money($check['cents'], $decimals));
            $x += $s['lineItemInterval.x'];
            if ($x > $s['max.x']) {
                $x = $s['leftX'];
                $y += $s['lineItemInterval.y'];
            }
        }

        $items[] = self::rightAligned($s['subTotal.x'], $s['subTotal.y'], $totalText);
        $items[] = self::rightAligned($s['topTotal.x'], $s['topTotal.y'], $totalText);
        $items[] = self::rightAligned($s['numberOfItems.x'], $s['numberOfItems.y'], (string) $itemCount);

        return [
            'items' => $items,
            'date' => DateTimeUtils::formatDate($date),
            'perforation_y' => $s['perforationY'],
            'title_x' => $s['titleX'],
            'date_x' => $s['date2X'],
            'stub_x' => $s['date1.x'],
            'stub_y' => $s['perforationY'] + 2 * $s['lineItemInterval.y'],
            'totals_x' => $s['date1.x'] + 125,
        ];
    }

    private static function rightAligned(float $x, float $y, string $text): array
    {
        return [
            'left' => $x + 10 - self::TICKET_VALUE_WIDTH,
            'top' => $y,
            'width' => self::TICKET_VALUE_WIDTH,
            'text' => $text,
            'align' => 'right',
        ];
    }

    /**
     * A currency without a minor unit prints whole amounts without decimals; a fractional amount keeps
     * its cents so the slip never rounds money away.
     */
    private static function money(int $cents, int $decimals): string
    {
        return CurrencyFormatter::format($cents / 100, $cents % 100 === 0 ? $decimals : 2);
    }
}
