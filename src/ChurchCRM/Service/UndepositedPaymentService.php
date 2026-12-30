<?php

namespace ChurchCRM\Service;

use ChurchCRM\model\ChurchCRM\Map\PledgeTableMap;
use ChurchCRM\model\ChurchCRM\Pledge;
use ChurchCRM\model\ChurchCRM\PledgeQuery;
use ChurchCRM\Portal\PortalGivingHistoryService;
use ChurchCRM\Utils\CurrencyFormatter;
use Propel\Runtime\ActiveQuery\Criteria;

/**
 * Payments that are on no deposit, from any year, one entry per payment (group key) with
 * the total of its fund rows. Imported giving history is never on a deposit, so it is
 * left out unless asked for.
 */
class UndepositedPaymentService
{
    /**
     * @param string $from ISO date or '' for no lower bound
     * @param string $to ISO date or '' for no upper bound
     *
     * @return array{
     *   payments: list<array{groupKey: string, url: string, date: string, givenBy: string, anonymous: bool, method: string,
     *     funds: list<string>, fundLabel: string, amount: string, cents: int, problem: bool, imported: bool}>,
     *   count: int,
     *   total: string,
     *   importedHidden: int
     * }
     */
    public function list(string $from = '', string $to = '', bool $withImported = false): array
    {
        $rows = $this->query($from, $to)
            ->_if(!$withImported)
                ->filterByImportBatchId(null, Criteria::ISNULL)
            ->_endif()
            ->joinWith('Family', Criteria::LEFT_JOIN)
            ->joinWith('Donor', Criteria::LEFT_JOIN)
            ->joinWith('DonationFund', Criteria::LEFT_JOIN)
            ->orderByDate()
            ->orderByGroupKey()
            ->orderById()
            ->find();

        /** @var array<string, list<Pledge>> $groups */
        $groups = [];
        foreach ($rows as $row) {
            $groups[(string) $row->getGroupKey()][] = $row;
        }

        $payments = [];
        $totalCents = 0;
        foreach ($groups as $groupKey => $group) {
            $payment = $this->present((string) $groupKey, $group);
            $totalCents += $payment['cents'];
            $payments[] = $payment;
        }

        return [
            'payments'       => $payments,
            'count'          => count($payments),
            'total'          => CurrencyFormatter::format($totalCents / 100),
            'importedHidden' => $withImported ? 0 : $this->importedCount($from, $to),
        ];
    }

    /**
     * How many payments that are not imported history are on no deposit, and their total.
     *
     * @return array{count: int, total: string}
     */
    public function summary(): array
    {
        $amounts = $this->query('', '')
            ->filterByImportBatchId(null, Criteria::ISNULL)
            ->select(['GroupKey', 'Amount'])
            ->find();

        $keys = [];
        $cents = 0;
        foreach ($amounts as $row) {
            $keys[(string) $row['GroupKey']] = true;
            $cents += (int) round((float) $row['Amount'] * 100);
        }

        return ['count' => count($keys), 'total' => CurrencyFormatter::format($cents / 100)];
    }

    private function importedCount(string $from, string $to): int
    {
        return $this->query($from, $to)
            ->filterByImportBatchId(null, Criteria::ISNOTNULL)
            ->select(['GroupKey'])
            ->distinct()
            ->find()
            ->count();
    }

    private function query(string $from, string $to): PledgeQuery
    {
        $query = PledgeQuery::create()
            ->filterByPledgeOrPayment(Pledge::TYPE_PAYMENT)
            ->condition('noDeposit', PledgeTableMap::COL_PLG_DEPID . ' IS NULL')
            ->condition('zeroDeposit', PledgeTableMap::COL_PLG_DEPID . ' = ?', 0)
            ->where(['noDeposit', 'zeroDeposit'], Criteria::LOGICAL_OR);
        if ($from !== '') {
            $query->filterByDate($from, Criteria::GREATER_EQUAL);
        }
        if ($to !== '') {
            $query->filterByDate($to, Criteria::LESS_EQUAL);
        }
        // A payment with any fund row on a deposit is on that deposit, not on none.
        $keys = (clone $query)->select(['GroupKey'])->distinct()->find()->getData();
        $onDeposit = $keys === [] ? [] : PledgeQuery::create()
            ->filterByPledgeOrPayment(Pledge::TYPE_PAYMENT)
            ->filterByDepId(0, Criteria::GREATER_THAN)
            ->filterByGroupKey($keys, Criteria::IN)
            ->select(['GroupKey'])
            ->distinct()
            ->find()
            ->getData();
        if ($onDeposit !== []) {
            $query->filterByGroupKey($onDeposit, Criteria::NOT_IN);
        }

        return $query;
    }

    /**
     * @param list<Pledge> $rows the fund rows of one payment
     *
     * @return array{groupKey: string, url: string, date: string, givenBy: string, anonymous: bool, method: string,
     *   funds: list<string>, fundLabel: string, amount: string, cents: int, problem: bool, imported: bool}
     */
    private function present(string $groupKey, array $rows): array
    {
        $first = $rows[0];
        $cents = 0;
        $funds = [];
        foreach ($rows as $row) {
            $cents += (int) round((float) $row->getAmount() * 100);
            $fund = $row->getDonationFund()?->getName();
            if ($fund !== null) {
                $funds[] = $fund;
            }
        }
        $funds = array_values(array_unique($funds));

        $person = $first->getPerId() !== null ? $first->getDonor() : null;
        $family = $first->getFamId() !== null ? $first->getFamily() : null;
        $givenBy = $person?->getFullName() ?? $family?->getName() ?? '';
        $checkNo = $first->getCheckNo();

        return [
            'groupKey'  => $groupKey,
            'url'       => FinancialService::viewUrl($groupKey, Pledge::TYPE_PAYMENT),
            'date'      => (string) $first->getDate('Y-m-d'),
            'givenBy'   => $givenBy !== '' ? $givenBy : gettext('Anonymous'),
            'anonymous' => $givenBy === '',
            'method'    => PortalGivingHistoryService::methodLabel($first->getMethod()) . ($checkNo ? ' #' . $checkNo : ''),
            'funds'     => $funds,
            'fundLabel' => count($funds) > 1 ? sprintf(ngettext('%d fund', '%d funds', count($funds)), count($funds)) : ($funds[0] ?? ''),
            'amount'    => CurrencyFormatter::format($cents / 100),
            'cents'     => $cents,
            'problem'   => array_any($rows, static fn (Pledge $row): bool => (bool) $row->getProblem()),
            'imported'  => $first->getImportBatchId() !== null,
        ];
    }
}
