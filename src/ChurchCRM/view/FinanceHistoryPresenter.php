<?php

namespace ChurchCRM\view;

use ChurchCRM\model\ChurchCRM\DonationFundQuery;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\Service\FinancialService;
use ChurchCRM\Utils\CurrencyFormatter;
use ChurchCRM\Utils\DateTimeUtils;

/**
 * Finance audit entries (FinanceAuditService::history()) as lines a treasurer reads:
 * what happened, and for an edit, which fields of which fund changed from what to what.
 */
final class FinanceHistoryPresenter
{
    private const string PROBLEM_CLEAR = 'payment.problem-clear';

    private const array FIELDS = [
        'amount', 'date', 'fyId', 'schedule', 'installmentAmount', 'firstInstallment', 'lastInstallment',
        'method', 'checkNo', 'transferReference', 'familyId', 'personId', 'depositId', 'nonDeductible', 'comment',
    ];

    /** @var array<int, string> */
    private array $funds = [];

    /** @var array<string, array<int, string>> */
    private array $names = ['familyId' => [], 'personId' => []];

    /**
     * @param array<int, array<string, mixed>> $history
     *
     * @return array<int, array{date: string, actor: string, label: string, lines: string[]}>
     */
    public function present(array $history): array
    {
        $this->loadNames(array_filter($history, static fn (array $entry): bool => $entry['action'] !== self::PROBLEM_CLEAR));

        return array_map(fn (array $entry): array => [
            'date'  => DateTimeUtils::formatDate(new \DateTimeImmutable($entry['date']), true),
            'actor' => $entry['actor']['name'],
            'label' => $this->label($entry['action']),
            'lines' => $entry['action'] === self::PROBLEM_CLEAR
                ? self::problemClearLines($entry['before'] ?? [], $entry['after'] ?? [])
                : $this->lines($entry['before'] ?? [], $entry['after'] ?? []),
        ], $history);
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     *
     * @return string[]
     */
    private static function problemClearLines(array $before, array $after): array
    {
        $lines = [];
        if (!empty($before['flaggedFunds'])) {
            $lines[] = sprintf(gettext('Flagged funds: %s'), implode(', ', $before['flaggedFunds']));
        }
        if (isset($after['note'])) {
            $lines[] = sprintf(gettext('What was checked: %s'), $after['note']);
        }

        return $lines;
    }

    /**
     * Deposit status changes, with the reason given for a reopen.
     *
     * @param array<int, array<string, mixed>> $history FinanceAuditService::history() for one deposit
     *
     * @return array<int, array{date: string, actor: string, label: string, lines: string[]}>
     */
    public function presentDeposit(array $history): array
    {
        return array_map(fn (array $entry): array => [
            'date'  => DateTimeUtils::formatDate(new \DateTimeImmutable($entry['date']), true),
            'actor' => $entry['actor']['name'],
            'label' => $this->label($entry['action']),
            'lines' => isset($entry['after']['reason']) ? [sprintf(gettext('Reason: %s'), $entry['after']['reason'])] : [],
        ], $history);
    }

    /**
     * @param array<int, array<string, mixed>> $deposits FinanceAuditService::paymentsRemovedWithDeletedDeposits()
     *
     * @return array<int, array{depositId: int, date: string, actor: string, total: string, payments: array<int, array{givenBy: string, date: string, method: string, funds: string[], total: string}>}>
     */
    public function presentRemovedDeposits(array $deposits): array
    {
        $payments = array_merge(...array_column($deposits, 'payments'));
        $this->loadNames(array_map(static fn (array $payment): array => ['before' => $payment['rows']], $payments));

        return array_map(function (array $deposit): array {
            $depositTotal = 0.0;
            $payments = [];
            foreach ($deposit['payments'] as $payment) {
                $first = $payment['rows'][0];
                $total = array_sum(array_map(static fn (array $row): float => (float) $row['amount'], $payment['rows']));
                $depositTotal += $total;
                $method = self::methodLabel((string) $first['method']);
                $payments[] = [
                    'givenBy' => $this->givenBy($first),
                    'date'    => $this->value('date', $first['date']),
                    'method'  => empty($first['checkNo']) ? $method : $method . ' #' . $first['checkNo'],
                    'funds'   => array_map(fn (array $row): string => $this->fundName($row['fundId']) . ': ' . CurrencyFormatter::format((float) $row['amount']), $payment['rows']),
                    'total'   => CurrencyFormatter::format($total),
                ];
            }

            return [
                'depositId' => $deposit['depositId'],
                'date'      => DateTimeUtils::formatDate(new \DateTimeImmutable($deposit['date']), true),
                'actor'     => $deposit['actor']['name'],
                'total'     => CurrencyFormatter::format($depositTotal),
                'payments'  => $payments,
            ];
        }, $deposits);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function givenBy(array $row): string
    {
        if (!empty($row['personId'])) {
            return $this->value('personId', $row['personId']);
        }

        return empty($row['familyId']) ? gettext('Anonymous') : $this->value('familyId', $row['familyId']);
    }

    private function label(string $action): string
    {
        return match ($action) {
            'attribution.change'         => gettext('Given by changed'),
            'attribution.family-merge'   => gettext('Moved with a family merge'),
            'attribution.family-change'  => gettext("Moved to the giver's new family"),
            'attribution.person-deleted' => gettext('Giver deleted'),
            'deposit.reopen'             => gettext('Reopened'),
            'deposit.close'              => gettext('Closed'),
            self::PROBLEM_CLEAR          => gettext('Problem flag cleared'),
            default                      => match (substr($action, strpos($action, '.') + 1)) {
                'create' => gettext('Recorded'),
                'update' => gettext('Edited'),
                'delete' => gettext('Deleted'),
                default  => $action,
            },
        };
    }

    /**
     * @param array<int, array<string, mixed>> $before
     * @param array<int, array<string, mixed>> $after
     *
     * @return string[]
     */
    private function lines(array $before, array $after): array
    {
        $beforeById = array_column($before, null, 'id');
        $afterById = array_column($after, null, 'id');
        $lines = [];
        foreach (array_unique(array_merge(array_keys($beforeById), array_keys($afterById))) as $id) {
            $old = $beforeById[$id] ?? null;
            $new = $afterById[$id] ?? null;
            $fund = $this->fundName(($new ?? $old)['fundId'] ?? null);
            if ($old === null) {
                $lines[] = $fund . ': ' . CurrencyFormatter::format((float) $new['amount']);
                continue;
            }
            if ($new === null) {
                $lines[] = sprintf(gettext('%1$s: %2$s removed'), $fund, CurrencyFormatter::format((float) $old['amount']));
                continue;
            }
            foreach (self::FIELDS as $field) {
                $oldValue = $old[$field] ?? null;
                $newValue = $new[$field] ?? null;
                $changed = $field === 'transferReference'
                    ? (string) $oldValue !== (string) $newValue
                    : $oldValue != $newValue;
                if ($changed) {
                    $lines[] = sprintf('%s, %s: %s → %s', $fund, $this->fieldLabel($field), $this->value($field, $oldValue), $this->value($field, $newValue));
                }
            }
        }

        return $lines;
    }

    private function fieldLabel(string $field): string
    {
        return match ($field) {
            'amount'            => gettext('Amount'),
            'date'              => gettext('Date'),
            'fyId'              => gettext('Fiscal Year'),
            'schedule'          => gettext('Schedule'),
            'installmentAmount' => gettext('Amount per installment'),
            'firstInstallment'  => gettext('First installment'),
            'lastInstallment'   => gettext('Last installment on or before'),
            'method'            => gettext('Method'),
            'checkNo'           => gettext('Check #'),
            'transferReference' => gettext('Transfer Reference'),
            'familyId'          => gettext('Family'),
            'personId'          => gettext('Given by'),
            'depositId'         => gettext('Deposit'),
            'nonDeductible'     => gettext('Non-Deductible'),
            default             => gettext('Comment'),
        };
    }

    private function value(string $field, mixed $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        return match ($field) {
            'amount', 'installmentAmount', 'nonDeductible'  => CurrencyFormatter::format((float) $value),
            'date', 'firstInstallment', 'lastInstallment'   => DateTimeUtils::formatDate((string) $value),
            'fyId'                                          => FinancialService::formatFiscalYear((int) $value),
            'familyId', 'personId'                          => $this->names[$field][(int) $value] ?? '#' . $value,
            'depositId'                                     => '#' . $value,
            'method'                                        => self::methodLabel((string) $value),
            'schedule'                                      => self::scheduleLabel((string) $value),
            default                                         => (string) $value,
        };
    }

    private static function methodLabel(string $method): string
    {
        return match ($method) {
            'CHECK'      => gettext('Check Payment'),
            'CASH'       => gettext('Cash'),
            'CREDITCARD' => gettext('Credit Card'),
            'BANKDRAFT'  => gettext('Bank Draft'),
            'TRANSFER'   => gettext('Bank Transfer'),
            'NONCASH'    => gettext('Gift in kind'),
            default      => $method,
        };
    }

    private static function scheduleLabel(string $schedule): string
    {
        return match ($schedule) {
            'Once'      => gettext('Once'),
            'Weekly'    => gettext('Weekly'),
            'Monthly'   => gettext('Monthly'),
            'Quarterly' => gettext('Quarterly'),
            'Other'     => gettext('Other'),
            default     => $schedule,
        };
    }

    private function fundName(mixed $fundId): string
    {
        return $this->funds[(int) $fundId] ?? gettext('Fund');
    }

    /**
     * @param array<int, array<string, mixed>> $history
     */
    private function loadNames(array $history): void
    {
        $ids = ['familyId' => [], 'personId' => []];
        foreach ($history as $entry) {
            foreach (array_merge($entry['before'] ?? [], $entry['after'] ?? []) as $row) {
                foreach (array_keys($ids) as $field) {
                    if (!empty($row[$field])) {
                        $ids[$field][(int) $row[$field]] = true;
                    }
                }
            }
        }
        foreach (DonationFundQuery::create()->find() as $fund) {
            $this->funds[(int) $fund->getId()] = (string) $fund->getName();
        }
        foreach (FamilyQuery::create()->filterById(array_keys($ids['familyId']))->find() as $family) {
            $this->names['familyId'][(int) $family->getId()] = (string) $family->getName();
        }
        foreach (PersonQuery::create()->filterById(array_keys($ids['personId']))->find() as $person) {
            $this->names['personId'][(int) $person->getId()] = $person->getFullName();
        }
    }
}
