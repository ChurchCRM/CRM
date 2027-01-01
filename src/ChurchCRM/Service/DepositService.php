<?php
namespace ChurchCRM\Service;

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\Deposit;
use ChurchCRM\model\ChurchCRM\DepositQuery;
use ChurchCRM\model\ChurchCRM\Map\DepositTableMap;
use ChurchCRM\model\ChurchCRM\Map\DonationFundTableMap;
use ChurchCRM\model\ChurchCRM\Map\PledgeTableMap;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\Pledge;
use ChurchCRM\model\ChurchCRM\PledgeQuery;
use ChurchCRM\Plugin\Hook\HookManager;
use ChurchCRM\Plugin\Hooks;
use ChurchCRM\Utils\CurrencyFormatter;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\FiscalYearUtils;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\Emails\notifications\DepositPostedEmail;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Propel;

class DepositService {
    /**
     * Column headers for deposit payment CSV exports.
     * Used by both the bulk and per-deposit CSV endpoints.
     * Extracted here so all callers stay in sync automatically.
     */
    public const EXPORT_HEADERS = [
        'Deposit ID',
        'Pledge ID',
        'Family Name',
        'Date',
        'Amount',
        'Fund',
        'Method',
        'Check No',
        'Comment',
        'Fiscal Year',
        'Transfer Reference',
    ];
    /**
     * @return \stdClass[]
     */
    public function getPayments($depID = null): array
    {
        AuthService::requireUserGroupMembership('bFinance');
        $query = PledgeQuery::create()
            ->joinWithDonationFund()    // DonationFund is always required — INNER JOIN preserves data-integrity guard
            ->leftJoinWithFamily();      // Family is optional (anonymous donors have no Family row)
        if ($depID) {
            $query->filterByDepositPayments((int) $depID);
        }
        $pledges = $query->find();
        $payments = [];
        foreach ($pledges as $pledge) {
            $family = $pledge->getFamily();
            $donationFund = $pledge->getDonationFund();
            $values = new \stdClass();
            $values->plg_plgID = $pledge->getId();
            $values->plg_FamID = $pledge->getFamId();
            $values->familyString = $family ? $family->getFamilyString() : '';
            $values->plg_FYID = $pledge->getFyId();
            $values->FiscalYear = $pledge->getFyId() ? FinancialService::formatFiscalYear((int) $pledge->getFyId()) : '';
            $values->plg_date = $pledge->getDate();
            $values->plg_amount = $pledge->getAmount();
            $values->plg_schedule = $pledge->getSchedule();
            $values->plg_method = $pledge->getMethod();
            $values->plg_comment = $pledge->getComment();
            $values->plg_DateLastEdited = $pledge->getDateLastEdited();
            $values->plg_EditedBy = $pledge->getEditedBy();
            $values->plg_PledgeOrPayment = $pledge->getPledgeOrPayment();
            $values->plg_fundID = $pledge->getFundId();
            $values->fun_Name = $donationFund ? $donationFund->getName() : '';
            $values->plg_depID = $pledge->getDepId();
            $values->plg_CheckNo = $pledge->getCheckNo();
            $values->plg_TransferReference = $pledge->getTransferReference();
            $values->plg_Problem = $pledge->getProblem();
            $values->plg_scanString = $pledge->getScanString();
            $values->plg_aut_ID = $pledge->getAutId();
            $values->plg_aut_Cleared = $pledge->getAutCleared();
            $values->plg_aut_ResultID = $pledge->getAutResultId();
            $values->plg_NonDeductible = $pledge->getNondeductible();
            $values->plg_GroupKey = $pledge->getGroupKey();
            $payments[] = $values;
        }
        return $payments;
    }
    public function setDeposit(string $depositType, string $depositComment, string $depositDate, $iDepositSlipID = null, ?bool $depositClosed = false): void
    {
        AuthService::requireUserGroupMembership('bFinance');
        if ($iDepositSlipID) {
            $deposit = DepositQuery::create()->findOneById($iDepositSlipID);
            // setDate() would accept "tomorrow" or a locale date and store a different day.
            if (DateTimeUtils::parseIsoDate($depositDate) === '') {
                throw new \InvalidArgumentException(gettext('Invalid deposit date.'));
            }
            // Reopening has its own action that records a reason (reopenDeposit).
            if ($depositClosed === false && $deposit->getClosed()) {
                throw new \DomainException(gettext('This deposit is closed. Reopen it with a reason before changing its status.'));
            }
            $connection = Propel::getWriteConnection(DepositTableMap::DATABASE_NAME);
            $closing = $connection->transaction(function () use ($deposit, $iDepositSlipID, $depositType, $depositDate, $depositComment, $depositClosed, $connection): bool {
                FinanceAuditService::lockActor(null, $connection);
                // Only the request whose write moves the stored row from open to closed
                // announces it, so two saves of the same open deposit fire the hook once.
                $closing = $depositClosed && DepositQuery::create()
                    ->filterById($iDepositSlipID)
                    ->filterByClosed(false)
                    ->update(['Closed' => true], $connection) === 1;
                $deposit
                    ->setType($depositType)
                    ->setDate($depositDate)
                    ->setComment($depositComment)
                    ->setEnteredby(AuthenticationManager::getCurrentUser()->getId());
                // A null status leaves the column out of the write, so a reopen saved meanwhile stands.
                if ($depositClosed !== null) {
                    $deposit->setClosed(intval($depositClosed));
                }
                $deposit->save($connection);
                if ($closing) {
                    (new FinanceAuditService())->record('deposit.close', FinanceAuditService::ENTITY_DEPOSIT, (string) $iDepositSlipID, ['closed' => false], ['closed' => true], null, $connection);
                }

                return $closing;
            });
            if ($closing) {
                HookManager::doAction(Hooks::DEPOSIT_CLOSED, $deposit);
                if (SystemConfig::getBooleanValue('bEnableDepositPostedNotification')) {
                    $toAddress = SystemConfig::getValue('sToEmailAddress');
                    if (!empty($toAddress)) {
                        $email = new DepositPostedEmail([$toAddress], $deposit, $this->getDepositTotal($iDepositSlipID));
                        $email->send();
                    }
                }
            }
        } else {
            $deposit = new Deposit();
            $deposit
                ->setDate($depositDate)
                ->setComment($depositComment)
                ->setEnteredby(AuthenticationManager::getCurrentUser()->getId())
                ->setType($depositType);
            $deposit->save();
            $deposit->reload();

            $iDepositSlipID = $deposit->getId();
        }
        FinanceSessionService::selectDeposit((int) $iDepositSlipID);
    }

    /**
     * Reopen a closed deposit so its payments can be corrected, recording who, when and why.
     *
     * @throws \InvalidArgumentException when the reason is blank
     * @throws \DomainException when the deposit is already open
     */
    public function reopenDeposit(int $depositId, string $reason): void
    {
        AuthService::requireUserGroupMembership('bFinance');
        // A reason made only of Unicode spaces (NBSP, BOM) is blank too.
        $reason = mb_trim(str_replace("\u{FEFF}", '', $reason));
        if ($reason === '') {
            throw new \InvalidArgumentException(gettext('Enter a reason for reopening this deposit.'));
        }
        $connection = Propel::getWriteConnection(DepositTableMap::DATABASE_NAME);
        $connection->transaction(function () use ($depositId, $reason, $connection): void {
            FinanceAuditService::lockActor(null, $connection);
            // Only the request that moves the row from closed to open records it.
            $reopened = DepositQuery::create()
                ->filterById($depositId)
                ->filterByClosed(true)
                ->update(['Closed' => false], $connection) === 1;
            if (!$reopened) {
                throw new \DomainException(gettext('This deposit is already open.'));
            }
            (new FinanceAuditService())->record('deposit.reopen', FinanceAuditService::ENTITY_DEPOSIT, (string) $depositId, ['closed' => true], ['closed' => false, 'reason' => $reason], null, $connection);
        });
        FinanceSessionService::selectDeposit($depositId);
    }

    public function getDepositTotal($id, $type = null)
    {
        AuthService::requireUserGroupMembership('bFinance');
        $query = PledgeQuery::create()
            ->filterByDepId($id)
            ->filterByPledgeOrPayment('Payment')
            ->filterOutGiftsInKind();
        if ($type) {
            $query->filterByMethod($type);
        }
        $total = 0;
        foreach ($query->find() as $pledge) {
            $total += $pledge->getAmount();
        }
        return $total;
    }

    /**
     * The gifts in kind on a deposit, listed apart from its money: date, giver, fund, what was
     * given and the giver's estimate, one entry per gift.
     *
     * @return list<array{url: string, date: string, from: string, fund: string, description: string, estimate: string}>
     */
    public static function giftsInKind(int $depositId): array
    {
        $gifts = [];
        $rows = PledgeQuery::create()
            ->filterByDepositPayments($depositId)
            ->filterByMethod(Pledge::METHOD_GIFT_IN_KIND)
            ->leftJoinWithFamily()
            ->leftJoinWithDonationFund()
            ->orderByDate()
            ->orderById()
            ->find();
        foreach ($rows as $row) {
            $gifts[] = [
                'url' => FinancialService::viewUrl((string) $row->getGroupKey(), Pledge::TYPE_PAYMENT),
                'date' => DateTimeUtils::formatDate($row->getDate('Y-m-d')),
                'from' => $row->getFamily()?->getName() ?? gettext('Anonymous'),
                'fund' => $row->getDonationFund()?->getName() ?? gettext('Undesignated'),
                'description' => trim((string) $row->getComment()),
                'estimate' => CurrencyFormatter::format((float) $row->getAmount()),
            ];
        }

        return $gifts;
    }

    public function getDepositPDF($depID): void
    {
    }

    public function getViewURI(string $Id): string
    {
        return SystemURLs::getRootPath() . '/finance/deposit/' . $Id;
    }

    /**
     * Get pledges or payments from a deposit, grouped by GroupKey
     * @param int $depositId The deposit ID
     * @param string $type Must be exactly 'Pledge' or 'Payment' (case-sensitive)
     * @return array Array of pledge/payment records with FamilyString and FundName populated,
     *               and PaymentFlagged set when any fund row of the group is flagged as a problem
     */
    public function getDepositItemsByType(int $depositId, string $type): array
    {
        AuthService::requireUserGroupMembership('bFinance');
        if (!in_array($type, ['Pledge', 'Payment'], true)) {
            throw new \InvalidArgumentException("Type must be 'Pledge' or 'Payment'");
        }
        
        $items = PledgeQuery::create()
            ->filterByDepId($depositId)
            ->filterByPledgeOrPayment($type)
            ->groupByGroupKey()
            ->addAsColumn('sumAmount', 'SUM(' . PledgeTableMap::COL_PLG_AMOUNT . ')')
            ->addAsColumn('FundName', 'GROUP_CONCAT(' . DonationFundTableMap::COL_FUN_NAME . " SEPARATOR ', ')")
            ->addAsColumn('PaymentFlagged', 'MAX(COALESCE(' . PledgeTableMap::COL_PLG_PROBLEM . ', 0))')
            ->joinDonationFund()
            ->leftJoinWithFamily()
            ->orderBy('GroupKey', 'ASC')
            ->find();

        // Propel's ObjectCollection::toArray() doesn't call individual model's toArray(),
        // so we iterate to ensure each Pledge's custom toArray() executes (which populates FamilyString).
        // sumAmount_formatted is added here so the API contract (raw + formatted sibling) is met.
        return array_map(function ($pledge) {
            $row = $pledge->toArray();
            $row['sumAmount_formatted'] = CurrencyFormatter::format($row['sumAmount'] ?? null);
            $row['PaymentFlagged'] = (bool) ($row['PaymentFlagged'] ?? false);
            return $row;
        }, iterator_to_array($items));
    }

    public function createDeposit(string $depositType, string $depositComment, string $depositDate): Deposit
    {
        if (DateTimeUtils::parseIsoDate($depositDate) === '') {
            throw new \InvalidArgumentException(gettext('Invalid deposit date.'));
        }
        $deposit = new Deposit();
        $deposit->setType($depositType);
        $deposit->setComment(InputUtils::sanitizeAndEscapeText($depositComment));
        $deposit->setDate($depositDate);
        $deposit->save();
        return $deposit;
    }

    /**
     * Search deposits with optional filters.
     *
     * Supported filters (all optional, pass '' or null to skip):
     *   dateStart   string  Filter deposits on or after this date (Y-m-d)
     *   dateEnd     string  Filter deposits on or before this date (Y-m-d)
     *   depositId   int     Filter by exact deposit ID
     *   closed      string  '0' = open, '1' = closed, '' = all
     *   enteredBy   int     Filter by teller (dep_EnteredBy person ID)
     *   fundId      int     Filter by donation fund (deposits with at least one pledge in that fund)
     *   amountMin   float   Filter by minimum total deposit amount
     *   amountMax   float   Filter by maximum total deposit amount
     *
     * Returns an array of deposit row arrays, each including 'totalAmount' and 'tellerName'.
     *
     * @param array<string, mixed> $filters
     */
    public function searchDeposits(array $filters = []): array
    {
        AuthService::requireUserGroupMembership('bFinance');

        // DepositQuery::preSelect() automatically joins Pledge, groups by Deposit.Id,
        // and adds the totalAmount virtual column.
        $query = DepositQuery::create();

        // An explicitly typed date range always wins over the ambient FY
        // selector: the search form submits both together (the FY <select>
        // always has a value, defaulting to the current FY), so a user who
        // fills in dateStart/dateEnd without first switching the dropdown to
        // "All Time" must still get the date range they asked for, not have
        // it silently discarded in favor of whatever FY happened to be
        // selected.
        if (!empty($filters['dateStart']) || !empty($filters['dateEnd'])) {
            if (!empty($filters['dateStart'])) {
                $query->filterByDate(['min' => $filters['dateStart']]);
            }
            if (!empty($filters['dateEnd'])) {
                $query->filterByDate(['max' => $filters['dateEnd']]);
            }
        } elseif (!empty($filters['fyid']) && (int) $filters['fyid'] > 0) {
            $fyDates = FiscalYearUtils::getFiscalYearDatesById((int) $filters['fyid']);
            $query->filterByDate(['min' => $fyDates['startDate'], 'max' => $fyDates['endDate']]);
        }
        if (!empty($filters['depositId'])) {
            $query->filterById((int) $filters['depositId']);
        }
        if (!empty($filters['depositIds'])) {
            $ids = array_values(array_filter(array_map(intval(...), explode(',', (string) $filters['depositIds']))));
            $query->filterById($ids === [] ? [0] : $ids);
        }
        if (isset($filters['closed']) && $filters['closed'] !== '') {
            $query->filterByClosed((bool) ((int) $filters['closed']));
        }
        if (!empty($filters['enteredBy'])) {
            $query->filterByEnteredby((int) $filters['enteredBy']);
        }
        if (!empty($filters['fundId'])) {
            // preSelect already INNER JOINs pledge_plg; add a WHERE on the fund
            // column directly to avoid usePledgeQuery() conflicting with preSelect.
            $query->where('pledge_plg.plg_fundID = ' . (int) $filters['fundId']);
        }
        $deposits = $query->orderByDate(Criteria::DESC)->find();

        // Collect unique teller IDs for a single bulk person lookup
        $tellerIds = [];
        $depositData = [];
        foreach ($deposits as $deposit) {
            $arr = $deposit->toArray();
            $arr['totalAmount'] = $deposit->getTotalAmount();
            $enteredBy = (int) $deposit->getEnteredby();
            if ($enteredBy > 0) {
                $tellerIds[] = $enteredBy;
            }
            $depositData[] = ['deposit' => $deposit, 'arr' => $arr, 'enteredBy' => $enteredBy];
        }

        // Bulk-load teller names to avoid N+1 queries
        $tellerMap = [];
        $uniqueTellerIds = array_unique(array_filter($tellerIds));
        if ($uniqueTellerIds !== []) {
            $persons = PersonQuery::create()->filterById($uniqueTellerIds)->find();
            foreach ($persons as $person) {
                $tellerMap[(int) $person->getId()] = trim($person->getFirstName() . ' ' . $person->getLastName());
            }
        }

        $amountMin = isset($filters['amountMin']) && $filters['amountMin'] !== '' ? (float) $filters['amountMin'] : null;
        $amountMax = isset($filters['amountMax']) && $filters['amountMax'] !== '' ? (float) $filters['amountMax'] : null;

        $result = [];
        foreach ($depositData as $item) {
            $arr = $item['arr'];
            $total = (float) ($arr['totalAmount'] ?? 0);
            // PHP-side amount range filter (Propel HAVING clauses on virtual columns
            // are unreliable with grouped queries — see FinancePaymentSearchResultProvider.php)
            if ($amountMin !== null && $total < $amountMin) {
                continue;
            }
            if ($amountMax !== null && $total > $amountMax) {
                continue;
            }
            $arr['tellerName'] = $tellerMap[$item['enteredBy']] ?? '';
            $result[] = $arr;
        }

        return $result;
    }

    /**
     * Get all payment rows for the given deposit IDs, normalized for export
     * (CSV, OFX, PDF).  Only Payment records (not Pledges) are included.
     *
     * IDs are sanitised to positive integers; invalid/zero IDs are silently
     * discarded.  Returns an empty array when no matching payments exist.
     *
     * @param int[] $ids  Deposit IDs to export
     * @return array[]    Rows keyed by field name (depositId, pledgeId, …)
     */
    public function getDepositsForExport(array $ids): array
    {
        AuthService::requireUserGroupMembership('bFinance');

        // Sanitise / whitelist IDs to positive integers
        $safeIds = array_values(array_filter(
            array_map(intval(...), $ids),
            fn(int $id): bool => $id > 0
        ));

        if ($safeIds === []) {
            return [];
        }

        $pledges = PledgeQuery::create()
            ->filterByDepId($safeIds)
            ->filterByPledgeOrPayment('Payment')
            ->joinWithDonationFund()
            ->leftJoinWithFamily()
            ->orderByDepId()
            ->orderByDate()
            ->find();

        $rows = [];
        foreach ($pledges as $pledge) {
            $family     = $pledge->getFamily();
            $fund       = $pledge->getDonationFund();
            $dateVal    = $pledge->getDate();
            $rows[] = [
                'depositId'  => (string) $pledge->getDepId(),
                'pledgeId'   => (string) $pledge->getId(),
                'familyName' => $family ? (string) $family->getName() : '',
                'date'       => $dateVal ? $dateVal->format('Y-m-d') : '',
                'amount'     => (string) $pledge->getAmount(),
                'fundName'   => $fund ? (string) $fund->getName() : '',
                'method'     => (string) $pledge->getMethod(),
                'checkNo'    => (string) $pledge->getCheckNo(),
                'comment'    => (string) $pledge->getComment(),
                'fiscalYear' => $pledge->getFyId()
                    ? FinancialService::formatFiscalYear((int) $pledge->getFyId())
                    : '',
                'transferReference' => (string) $pledge->getTransferReference(),
            ];
        }

        return $rows;
    }

    /**
     * Returns the count of open (non-closed) deposits.
     *
     * Used by the navigation menu counter to display the number of deposits
     * that are still open and need to be reviewed. Uses the same filtering
     * logic as FinancialService::getDepositStatistics() to ensure consistency.
     */
    public function getOpenDepositCount(): int
    {
        return DepositQuery::create()->filterByClosed(false)->count();
    }
}
