<?php

namespace ChurchCRM\Service;

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\PledgeGroupInput;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\MICRUtils;
use ChurchCRM\model\ChurchCRM\Deposit;
use ChurchCRM\model\ChurchCRM\DepositQuery;
use ChurchCRM\model\ChurchCRM\DonationFundQuery;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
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
use ChurchCRM\Utils\LoggerUtils;
use ChurchCRM\Utils\TransactionConflict;
use ChurchCRM\Service\AuthService;
use ChurchCRM\Service\DonationFundService;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Collection\ObjectCollection;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Map\TableMap;
use Propel\Runtime\Propel;

class FinancialService
{
    public function getPayments(?string $depID = null): array
    {
        $query = PledgeQuery::create();
        
        // If a specific deposit ID is provided, filter by that deposit
        if (!empty($depID)) {
            $query->filterByDepositPayments((int) $depID);
        } else {
            // Filter by user permissions (only when getting all payments)
            if (!empty(AuthenticationManager::getCurrentUser()->getShowSince())) {
                $query->filterByDate(AuthenticationManager::getCurrentUser()->getShowSince(), Criteria::GREATER_EQUAL);
            }
            if (!AuthenticationManager::getCurrentUser()->isShowPayments()) {
                $query->filterByPledgeOrPayment('Payment', Criteria::NOT_EQUAL);
            }
            if (!AuthenticationManager::getCurrentUser()->isShowPledges()) {
                $query->filterByPledgeOrPayment('Pledge', Criteria::NOT_EQUAL);
            }
        }
        
        $query->innerJoinDonationFund()->addAsColumn('PledgeName', DonationFundTableMap::COL_FUN_NAME);
        $data = $query->find();

        $rows = [];
        foreach ($data as $row) {
            $newRow['FormattedFY'] = $row->getFormattedFY();
            $newRow['GroupKey'] = $row->getGroupKey();
            $newRow['Amount'] = $row->getAmount();
            $newRow['Amount_formatted'] = CurrencyFormatter::format($row->getAmount());
            $newRow['Nondeductible'] = $row->getNondeductible();
            $newRow['Nondeductible_formatted'] = CurrencyFormatter::format($row->getNondeductible());
            $newRow['Schedule'] = $row->getSchedule();
            $newRow['Method'] = $row->getMethod();
            $newRow['TransferReference'] = $row->getTransferReference();
            $newRow['Comment'] = InputUtils::sanitizeAndEscapeText($row->getComment() ?? '');
            $newRow['PledgeOrPayment'] = $row->getPledgeOrPayment();
            $newRow['Date'] = $row->getDate('Y-m-d');
            $newRow['DateLastEdited'] = $row->getDateLastEdited('Y-m-d');
            $newRow['EditedBy'] = $row->getPerson() ? $row->getPerson()->getFullName() : '';
            $newRow['Fund'] = $row->getPledgeName();
            $rows[] = $newRow;
        }

        return $rows;
    }

    public function getMemberByScanString(string $tScanString): array
    {
        if (!SystemConfig::getBooleanValue('bUseScannedChecks')) {
            throw new \Exception('Scanned Checks is disabled');
        }

        $micrObj = new MICRUtils(); // Instantiate the MICR class
        $routeAndAccount = $micrObj->findRouteAndAccount($tScanString); // use routing and account number for matching
        if (!$routeAndAccount) {
            throw new \Exception('error in locating family');
        }
        $family = FamilyQuery::create()->filterByScanCheck($routeAndAccount)->findOne();
        $iCheckNo = $micrObj->findCheckNo($tScanString);

        return [
            'ScanString'      => $tScanString,
            'RouteAndAccount' => $routeAndAccount,
            'CheckNumber'     => $iCheckNo,
            'fam_ID'          => $family?->getId(),
            'fam_Name'        => $family?->getName(),
        ];
    }

    public function getDepositTotal($id, $type = null)
    {
        AuthService::requireUserGroupMembership('bFinance');
        $query = PledgeQuery::create()
            ->filterByDepId((int) $id)
            ->filterByPledgeOrPayment('Payment');
        if ($type) {
            $query->filterByMethod($type);
        }
        $query->addAsColumn('deposit_total', 'SUM(' . PledgeTableMap::COL_PLG_AMOUNT . ')')
            ->select(['deposit_total']);
        $deposit_total = $query->findOne();

        return $deposit_total;
    }
        // ...existing code...

    /**
     * URL of a pledge or payment group's page: /finance/payment/{groupKey} for a
     * payment, /finance/pledge/{groupKey} for anything else, with /edit appended
     * for the editor.
     */
    public static function viewUrl(string $groupKey, string $type, bool $edit = false): string
    {
        $section = $type === Pledge::TYPE_PAYMENT ? 'payment' : 'pledge';

        return SystemURLs::getRootPath() . '/finance/' . $section . '/' . rawurlencode($groupKey) . ($edit ? '/edit' : '');
    }

    /**
     * Return all pledge rows for a given GroupKey as a structured array.
     *
     * Includes family info, fund name, per-row amounts, and deposit association.
     *
     * @param string $groupKey
     * @return array{
     *   groupKey: string,
     *   familyId: int,
     *   familyName: string,
     *   date: string,
     *   fyId: int,
     *   method: string,
     *   checkNo: string|null,
     *   depositId: int|null,
     *   pledgeOrPayment: string,
     *   schedule: string|null,
     *   amountBasis: string,
     *   firstInstallment: string|null,
     *   lastInstallment: string|null,
     *   total: float,
     *   funds: list<array{
     *     fundId: int, fundName: string, amount: float,
     *     inputAmount: float, inputNonDeductible: float, nonDeductible: float, comment: string
     *   }>
     * }
     * @throws \InvalidArgumentException when the group key does not exist
     */
    public function getPledgesByGroupKey(string $groupKey): array
    {
        AuthService::requireUserGroupMembership('bFinance');

        $pledges = PledgeQuery::create()
            ->filterByGroupKey($groupKey)
            ->leftJoinWithDonationFund()
            ->leftJoinWithFamily()
            ->leftJoinWithDonor()
            ->orderById()
            ->find();

        if ($pledges->count() === 0) {
            throw new \InvalidArgumentException('Pledge group not found');
        }

        $funds = [];
        $total = 0.0;
        $header = null;

        foreach ($pledges as $pledge) {
            if ($header === null) {
                $family = $pledge->getFamily();
                $header = [
                    'groupKey'        => $pledge->getGroupKey(),
                    'familyId'        => (int) $pledge->getFamId(),
                    'familyName'      => $family ? $family->getFamilyString() : '',
                    'personId'        => $pledge->getPerId() === null ? null : (int) $pledge->getPerId(),
                    'personName'      => $pledge->getDonor()?->getFullName(),
                    'personDeceased'  => (bool) $pledge->getDonor()?->isDeceased(),
                    'date'            => $pledge->getDate('Y-m-d'),
                    'fyId'            => (int) $pledge->getFyId(),
                    'method'          => $pledge->getMethod() ?? '',
                    'checkNo'         => $pledge->getCheckNo(),
                    'transferReference' => $pledge->getTransferReference(),
                    'depositId'       => $pledge->getDepId() ? (int) $pledge->getDepId() : null,
                    'pledgeOrPayment' => $pledge->getPledgeOrPayment() ?? '',
                    'schedule'        => $pledge->getSchedule(),
                    'amountBasis'     => $pledge->getInstallmentAmount() === null ? 'total' : 'installment',
                    'firstInstallment' => $pledge->getFirstInstallment('Y-m-d'),
                    'lastInstallment' => $pledge->getLastInstallment('Y-m-d'),
                ];
            }

            $fund = $pledge->getDonationFund();
            $amount = (float) $pledge->getAmount();
            $total += $amount;

            $funds[] = [
                'id'                   => (int) $pledge->getId(),
                'fundId'               => (int) $pledge->getFundId(),
                'fundName'             => $fund ? $fund->getName() : '',
                'amount'               => $amount,
                'inputAmount'          => (float) ($pledge->getInstallmentAmount() ?? $amount),
                'inputNonDeductible'   => $pledge->getInstallmentAmount() !== null && $amount > 0
                    ? round((float) $pledge->getNondeductible() * (float) $pledge->getInstallmentAmount() / $amount, 2)
                    : (float) $pledge->getNondeductible(),
                'amount_formatted'     => CurrencyFormatter::format($amount),
                'nonDeductible'        => (float) $pledge->getNondeductible(),
                'nonDeductible_formatted' => CurrencyFormatter::format($pledge->getNondeductible()),
                'comment'              => $pledge->getComment() ?? '',
            ];
        }

        $header['total'] = $total;
        $header['total_formatted'] = CurrencyFormatter::format($total);
        $header['funds'] = $funds;

        return $header;
    }

    /**
     * Delete ALL pledge rows sharing a GroupKey (multi-fund aware).
     *
     * @param string $groupKey
     * @throws \InvalidArgumentException when the group key does not exist
     */
    public function deletePledgeGroup(string $groupKey): void
    {
        AuthService::requireUserGroupMembership('bFinance');
        PledgeWriter::forCurrentUser()->delete($groupKey);
    }

    public function getViewURI(string $Id): string
    {
        return SystemURLs::getRootPath() . '/finance/deposit/' . $Id;
    }

    private function validateDate(object $payment): void
    {
        // Validate Date
        if (isset($payment->Date) && strlen($payment->Date) > 0) {
            [$iYear, $iMonth, $iDay] = sscanf($payment->Date, '%04d-%02d-%02d');
            if (!checkdate($iMonth, $iDay, $iYear)) {
                throw new \Exception('Invalid Date');
            }
        }
    }

    private function validatePledgeHasNoDeposit(object $payment): void
    {
        if (($payment->type ?? null) === Pledge::TYPE_PLEDGE && !empty($payment->DepositID)) {
            throw new \Exception(gettext('A pledge cannot be added to a deposit.'));
        }
    }

    private function validateFund(object $payment): void
    {
        //Validate that the fund selection is valid:
        //If a single fund is selected, that fund must exist, and not equal the default "Select a Fund" selection.
        //If a split is selected, at least one fund must be non-zero, the total must add up to the total of all funds, and all funds in the split must be valid funds.
        $FundSplit = $payment->FundSplit;
        if (count($FundSplit) >= 1 && $FundSplit[0]->FundID !== 'None') { // split
            $nonZeroFundAmountEntered = 0;
            foreach ($FundSplit as $fund) {
                // Zero marks an unused allocation; a negative amount is refused, not dropped.
                if ((float) $fund->Amount < 0) {
                    throw new \UnexpectedValueException(sprintf(gettext('Each amount must be between %s and %s.'), '0.01', number_format(PledgeWriter::MAX_AMOUNT, 2)));
                }
                if ($fund->Amount > 0) {
                    $nonZeroFundAmountEntered++;
                }
            } // end foreach
            if (!$nonZeroFundAmountEntered) {
                throw new \Exception(gettext('At least one fund must have a non-zero amount.'));
            }
        } else {
            throw new \Exception('Must select a valid fund');
        }
    }

    /**
     * Counts with a share lock: a locking read sees a gift committed while the caller's transaction
     * waited on an earlier lock, though its snapshot may predate it, and holds the family's check
     * numbers until that transaction commits.
     */
    public function locateFamilyCheck(string $checkNumber, string $fam_ID, ?string $excludeGroupKey = null, ?ConnectionInterface $con = null)
    {
        AuthService::requireUserGroupMembership('bFinance');

        $query = PledgeQuery::create()
            ->filterByCheckNo($checkNumber)
            ->filterByFamId((int) $fam_ID);

        if ($excludeGroupKey !== null) {
            $query->filterByGroupKey($excludeGroupKey, Criteria::NOT_EQUAL);
        }

        return $query->lockForShare()->select(['Id'])->find($con)->count();
    }

    /**
     * @param ?string $excludeGroupKey when editing an existing pledge/payment, exclude its own
     *                                  rows from the duplicate-check-number lookup
     * @param ?ConnectionInterface $con the caller's write transaction, when it checks under its locks
     */
    public function validateChecks(object $payment, ?string $excludeGroupKey = null, bool $historical = false, ?ConnectionInterface $con = null): void
    {
        AuthService::requireUserGroupMembership('bFinance');
        if (empty($payment->type) || $payment->type !== 'Payment') {
            return;
        }
        $method = $payment->iMethod ?? '';
        if ($method === 'TRANSFER') {
            return;
        }
        $checkNumber = trim((string) ($payment->iCheckNo ?? ''));
        // Blank and 0 mean "no check number": churches that do not record numbers enter 0 for every check.
        $hasCheckNumber = ltrim($checkNumber, '0') !== '';

        if ($method === 'CHECK' && !$hasCheckNumber && !$historical && SystemConfig::getBooleanValue('bRequireCheckNumber')) {
            throw new \Exception(gettext('Must specify non-zero check number'));
        }
        if (!$hasCheckNumber) {
            return;
        }
        if ($method === 'CASH') {
            throw new \UnexpectedValueException(gettext("Check number not valid for 'CASH' payment"));
        }
        $familyId = $method === 'CHECK' && !$historical ? $this->checkFamilyId($payment, $excludeGroupKey, $con) : null;
        if ($familyId !== null && $this->locateFamilyCheck($checkNumber, (string) $familyId, $excludeGroupKey, $con)) {
            throw new \Exception("Check number '" . $checkNumber . "' for selected family already exists.");
        }
    }

    /**
     * The family a payment will be recorded for, as PledgeWriter::replace()
     * decides it: an edit that names or keeps the person a group is credited to,
     * or sends no family, keeps the group's family; otherwise the family sent,
     * else the giving person's. Locking reads, so the answer is current inside a transaction.
     */
    private function checkFamilyId(object $payment, ?string $groupKey, ?ConnectionInterface $con): ?int
    {
        $row = $groupKey === null ? null : PledgeQuery::create()->filterByGroupKey($groupKey)->orderById()->lockForShare()->select(['FamId', 'PerId'])->findOne($con);
        if (!empty($payment->PersonID) && $row !== null && (int) $row['PerId'] === (int) $payment->PersonID
            && (empty($payment->FamilyID) || (int) $payment->FamilyID === (int) $row['FamId'])) {
            return (int) $row['FamId'] > 0 ? (int) $row['FamId'] : null;
        }
        if (!empty($payment->FamilyID)) {
            return (int) $payment->FamilyID;
        }
        if (!empty($payment->PersonID)) {
            $familyId = PersonQuery::create()->filterById((int) $payment->PersonID)->lockForShare()->select(['FamId'])->findOne($con);

            return (int) $familyId > 0 ? (int) $familyId : null;
        }
        if ($row === null) {
            return null;
        }
        $keepsFamily = !property_exists($payment, 'FamilyID')
            || (!property_exists($payment, 'PersonID') && $row['PerId'] !== null);
        $familyId = (int) $row['FamId'];

        return $keepsFamily && $familyId > 0 ? $familyId : null;
    }

    /**
     * Normalise $payment->FundSplit to an array of stdClass objects.
     *
     * The legacy API and the new MVC editor both send FundSplit as a
     * JSON-encoded string.  validateFund() and PledgeGroupInput::fromPayload()
     * need an array; normalising once here avoids a PHP 8 TypeError from
     * count()-on-string.
     *
     * Accepts: JSON string  →  decoded to array of stdClass
     *          array        →  used as-is (future callers passing native arrays)
     *          stdClass     →  wrapped in a single-element array
     */
    private function normalizeFundSplit(object $payment): void
    {
        $raw = $payment->FundSplit ?? [];
        if (is_string($raw)) {
            $raw = json_decode($raw, false, 512);
        }
        if ($raw instanceof \stdClass) {
            $raw = [$raw];
        }
        $payment->FundSplit = is_array($raw) ? array_values($raw) : [];
    }

    public function submitPledgeOrPayment(object $payment): string
    {
        return $this->savedGroup($this->recordPledgeOrPayment($payment));
    }

    public function recordPledgeOrPayment(object $payment, bool $historical = false, ?int $batchId = null): string
    {
        AuthService::requireUserGroupMembership('bFinance');
        $this->normalizeFundSplit($payment);
        $this->validatePledgeHasNoDeposit($payment);
        $this->validateFund($payment);
        $this->validateChecks($payment, historical: $historical);
        $this->validateDate($payment);
        $payment->FundSplit = PledgeCommitmentService::allocations($payment, $payment->FundSplit);
        $input = PledgeGroupInput::fromPayload($payment);
        // An imported pledge keeps its period without per-installment amounts.
        if ($historical && $input->type === Pledge::TYPE_PLEDGE && $input->firstInstallment === null) {
            $input->firstInstallment = empty($payment->firstInstallment) ? null : (string) $payment->firstInstallment;
            $input->lastInstallment = empty($payment->lastInstallment) ? null : (string) $payment->lastInstallment;
        }

        $input->importBatchId = $batchId;

        return PledgeWriter::forCurrentUser()->create($input, historical: $historical);
    }

    /**
     * Update an existing pledge/payment group in place (PledgeWriter::replace()).
     *
     * @throws \InvalidArgumentException when the group key does not exist
     * @throws \DomainException when the group's deposit or the deposit it would move to is closed
     */
    public function updatePledgeOrPayment(object $payment, string $groupKey): string
    {
        AuthService::requireUserGroupMembership('bFinance');
        $this->normalizeFundSplit($payment);
        $this->validatePledgeHasNoDeposit($payment);
        $this->validateFund($payment);
        $this->validateDate($payment);

        $con = Propel::getWriteConnection(PledgeTableMap::DATABASE_NAME);
        $writer = TransactionConflict::retry($con, function () use ($payment, $groupKey, $con): PledgeWriter {
            $payment = clone $payment;
            $writer = PledgeWriter::forCurrentUser();
            // The family, donor and acting person before the group's rows (FinanceAuditService::lockActor()
            // has the order), so an edit that waits on a person merge or deletion holds nothing it needs.
            $writer->lockParties(PledgeGroupInput::fromPayload($payment), $con);
            $rows = PledgeQuery::create()->filterByGroupKey($groupKey)->orderById()->lockForUpdate()->find($con);
            // Checked under the group lock, so a family-change move cannot land between the check and the save.
            $this->validateChecks($payment, $groupKey, con: $con);
            foreach ($rows as $row) {
                if (!isset($payment->amountBasis) && $row->getInstallmentAmount() !== null) {
                    throw new \DomainException(gettext('Specify the amount basis when editing a recurring pledge.'));
                }
            }
            $payment->FundSplit = PledgeCommitmentService::allocations($payment, $payment->FundSplit);
            $input = PledgeGroupInput::fromPayload($payment);
            // A pledge with a period but no per-installment amounts (an imported one) keeps its period.
            $existing = $rows->getFirst();
            $input->importBatchId = $existing?->getImportBatchId();
            if ($existing !== null && $input->firstInstallment === null && $input->type === Pledge::TYPE_PLEDGE
                && $existing->getPledgeOrPayment() === Pledge::TYPE_PLEDGE && $existing->getInstallmentAmount() === null) {
                $input->firstInstallment = $existing->getFirstInstallment('Y-m-d');
                $input->lastInstallment = $existing->getLastInstallment('Y-m-d');
            }
            $writer->replace($groupKey, $input);
            // pledge_denominations_pdem has no Propel model, and installs without the legacy table skip the cleanup.
            try {
                $con->prepare('DELETE FROM pledge_denominations_pdem WHERE pdem_plg_GroupKey = :groupKey')
                    ->execute([':groupKey' => $groupKey]);
            } catch (\PDOException $e) {
                if ($e->getCode() !== '42S02') {
                    throw $e;
                }
            }

            return $writer;
        });
        $writer->releaseHooks();

        return $this->savedGroup($groupKey);
    }

    /**
     * The group a save just committed. A failure to read it back answers with the
     * group key alone: the save stands, and reporting it as failed invites a retry
     * that records the gift twice.
     */
    private function savedGroup(string $groupKey): string
    {
        try {
            return $this->getPledgeorPayment($groupKey);
        } catch (\Throwable $e) {
            try {
                // The group key, also in the edit URL, carries the family, fund, date and check number.
                LoggerUtils::getAppLogger()->error('Saved pledge group could not be read back', ['exception' => $e, LoggerUtils::OMIT_URL => true]);
            } catch (\Throwable) {
                // The gift is committed: a failed log write must not report it as failed, or the caller saves it again.
            }

            return json_encode(['GroupKey' => $groupKey]);
        }
    }

    public function getPledgeorPayment(string $GroupKey): string
    {
        AuthService::requireUserGroupMembership('bFinance');
        $total = 0;
        $pledges = PledgeQuery::create()->filterByGroupKey($GroupKey)->orderById()->find();
        $payment = new \stdClass();
        $payment->funds = [];
        foreach ($pledges as $row) {
            $family = FamilyQuery::create()->findOneById($row->getFamId());
            $payment->Family = $family?->getFamilyString() ?? '';
            $payment->Date = $row->getDate('Y-m-d');
            $payment->FYID = $row->getFyId();
            $payment->iMethod = $row->getMethod();
            $payment->transferReference = $row->getTransferReference();
            $fund = [];
            $fund['Id'] = $row->getId();
            $fund['FundID'] = $row->getFundId();
            $fund['Amount'] = $row->getAmount();
            $fund['amount_formatted'] = CurrencyFormatter::format($row->getAmount());
            $fund['NonDeductible'] = $row->getNondeductible();
            $fund['nonDeductible_formatted'] = CurrencyFormatter::format($row->getNondeductible());
            $fund['Comment'] = $row->getComment();
            $payment->funds[] = $fund;
            $total += $row->getAmount();
            $onePlgID = $row->getId();
            $oneFundID = $row->getFundId();
            $iOriginalSelectedFund = $oneFundID; // remember the original fund in case we switch to splitting
            $fund2PlgIds[$oneFundID] = $onePlgID;
        }
        $payment->GroupKey = $GroupKey;
        $payment->total = $total;
        $payment->total_formatted = CurrencyFormatter::format($total);

        return json_encode($payment);
    }

    public function getDepositPDF($depID): void
    {
    }

    /**
     * Format a fiscal year ID into a human-readable string.
     *
     * @param int $fyId Fiscal year ID
     * @return string Formatted fiscal year (e.g., "2024" or "2023/24")
     */
    public static function formatFiscalYear(int $fyId): string
    {
        return FiscalYearUtils::getFiscalYearDatesById($fyId)['label'];
    }

    // =========================================================================
    // Dashboard Methods
    // =========================================================================

    /**
     * Get deposit statistics (total, open, closed counts).
     *
     * @return array{total: int, open: int, closed: int}
     */
    public function getDepositStatistics(): array
    {
        return [
            'total' => DepositQuery::create()->count(),
            'open' => DepositQuery::create()->filterByClosed(false)->count(),
            'closed' => DepositQuery::create()->filterByClosed(true)->count(),
        ];
    }

    /**
     * Get recent deposits, optionally scoped to a specific fiscal year.
     *
     * @param int $limit Maximum number of deposits to return
     * @param int|null $fyid Fiscal year ID to filter by; null or 0 returns all time
     * @return ObjectCollection Collection of Deposit objects
     */
    public function getRecentDeposits(int $limit = 5, ?int $fyid = null): ObjectCollection
    {
        $query = DepositQuery::create()
            ->orderByDate(Criteria::DESC)
            ->orderById(Criteria::DESC)
            ->limit($limit);

        if ($fyid !== null && $fyid > 0) {
            $fyDates = FiscalYearUtils::getFiscalYearDatesById($fyid);
            $query->filterByDate(['min' => $fyDates['startDate'], 'max' => $fyDates['endDate']]);
        }

        return $query->find();
    }

    /**
     * Get the oldest fiscal year ID that has deposit data.
     *
     * Used to build the FY selector on the Finance Dashboard and Find Deposit Slip.
     *
     * @return int Oldest fiscal year ID (falls back to current FY when no deposits exist)
     */
    public function getOldestDepositFyId(): int
    {
        $oldest = DepositQuery::create()
            ->orderByDate(Criteria::ASC)
            ->findOne();
        if ($oldest === null) {
            return FiscalYearUtils::getCurrentFiscalYearId();
        }
        $dateStr = $oldest->getDate('Y-m-d');
        return FiscalYearUtils::getFiscalYearIdForDate(is_string($dateStr) ? $dateStr : '');
    }

    /**
     * Get available fiscal years for the deposit-based FY selector.
     *
     * @return array<int, array{id: int, label: string}>
     */
    public function getAvailableDepositFiscalYears(): array
    {
        return FiscalYearUtils::buildFiscalYearList($this->getOldestDepositFyId());
    }

    /**
     * Get the oldest fiscal year ID that has pledge/payment data (plg_date).
     *
     * Used to build the FY selector on the Finance Dashboard, where YTD stat
     * methods filter by pledge date — not deposit date. FYs that have pledges
     * but no deposit slips would be absent from the dropdown if we used the
     * deposit-based helper instead.
     *
     * @return int Oldest pledge FY ID (falls back to current FY when no pledges exist)
     */
    public function getOldestPledgeFyId(): int
    {
        $oldest = PledgeQuery::create()
            ->orderByFyId()          // plg_FYID is integer — no NULL risk (unlike plg_date)
            ->select(['FyId'])
            ->findOne();
        return $oldest !== null ? (int) $oldest : FiscalYearUtils::getCurrentFiscalYearId();
    }

    /**
     * Get available fiscal years for the pledge-based FY selector (Finance Dashboard).
     *
     * @return array<int, array{id: int, label: string}>
     */
    public function getAvailablePledgeFiscalYears(): array
    {
        return FiscalYearUtils::buildFiscalYearList($this->getOldestPledgeFyId());
    }

    /**
     * Get Year-to-Date payment total for a fiscal year (or all time when dates are null).
     *
     * @param string|null $fyStartDate Fiscal year start date; null = all time
     * @param string|null $fyEndDate   Fiscal year end date;   null = all time
     * @return float|null
     */
    public function getYtdPaymentTotal(?string $fyStartDate = null, ?string $fyEndDate = null): ?float
    {
        $query = PledgeQuery::create()
            ->filterByPledgeOrPayment('Payment');
        if ($fyStartDate !== null && $fyEndDate !== null) {
            $query->filterByDate(['min' => $fyStartDate, 'max' => $fyEndDate]);
        }
        return $query
            ->addAsColumn('TotalAmount', 'SUM(' . PledgeTableMap::COL_PLG_AMOUNT . ')')
            ->select(['TotalAmount'])
            ->findOne();
    }

    /**
     * @return array<int, array{fundId: int, name: string, amount: float}>
     */
    public function getYtdByFund(?string $fyStartDate = null, ?string $fyEndDate = null): array
    {
        $query = PledgeQuery::create()
            ->filterByPledgeOrPayment('Payment')
            ->leftJoinDonationFund()
            ->addAsColumn('FundName', DonationFundTableMap::COL_FUN_NAME)
            ->addAsColumn('TotalAmount', 'SUM(' . PledgeTableMap::COL_PLG_AMOUNT . ')')
            ->groupByFundId()
            ->groupBy(DonationFundTableMap::COL_FUN_NAME)
            ->orderBy('TotalAmount', Criteria::DESC)
            ->orderByFundId()
            ->select(['FundId', 'FundName', 'TotalAmount']);
        if ($fyStartDate !== null && $fyEndDate !== null) {
            $query->filterByDate(['min' => $fyStartDate, 'max' => $fyEndDate]);
        }

        $funds = [];
        foreach ($query->find() as $row) {
            $funds[] = [
                'fundId' => (int) $row['FundId'],
                'name'   => $row['FundName'] ?? gettext('Unknown Fund'),
                'amount' => (float) $row['TotalAmount'],
            ];
        }

        return $funds;
    }

    /**
     * Payment totals per fund per day, for the deposit chart (#11471).
     *
     * The day is the DEPOSIT date the payment was banked on, not the payment date:
     * the chart's day axis is the deposit date, so for each day the per-fund values
     * sum to the old per-deposit totals. Payments with no deposit have no deposit
     * date and are left out, as the old chart never showed them either. Funds with
     * no payments in the window are omitted.
     *
     * @return array{dates: list<string>, funds: list<array{fundId: int, name: string, data: list<float>}>}
     */
    public function getPaymentsByFundPerDay(?string $fromDate = null, ?string $toDate = null): array
    {
        $query = PledgeQuery::create()
            ->filterByPledgeOrPayment('Payment');
        // One deposit join, filtered by deposit date — see PledgeQuery::filterByDateRange():
        // opening a second useDepositQuery() (or an innerJoinWithDeposit() first) leaves
        // conditions pointing at a stale alias and the query returns no rows.
        $depositQuery = $query->useDepositQuery(null, Criteria::INNER_JOIN);
        if ($fromDate !== null) {
            $depositQuery->filterByDate($fromDate, Criteria::GREATER_EQUAL);
        }
        if ($toDate !== null) {
            $depositQuery->filterByDate($toDate, Criteria::LESS_EQUAL);
        }
        $depositQuery->endUse();
        $rows = $query
            ->leftJoinDonationFund()
            ->addAsColumn('FundName', DonationFundTableMap::COL_FUN_NAME)
            ->addAsColumn('DepositDate', DepositTableMap::COL_DEP_DATE)
            ->addAsColumn('TotalAmount', 'SUM(' . PledgeTableMap::COL_PLG_AMOUNT . ')')
            ->groupByFundId()
            ->groupBy(DonationFundTableMap::COL_FUN_NAME)
            ->groupBy(DepositTableMap::COL_DEP_DATE)
            ->select(['FundId', 'FundName', 'DepositDate', 'TotalAmount'])
            ->find();

        $dates = [];
        $funds = [];
        foreach ($rows as $row) {
            $date = (string) $row['DepositDate'];
            if (!in_array($date, $dates, true)) {
                $dates[] = $date;
            }
            $fundId = (int) $row['FundId'];
            if (!isset($funds[$fundId])) {
                $funds[$fundId] = [
                    'fundId' => $fundId,
                    'name'   => $row['FundName'] ?? gettext('Unknown Fund'),
                    'total'  => 0.0,
                    'byDate' => [],
                ];
            }
            $amount = (float) $row['TotalAmount'];
            $funds[$fundId]['byDate'][$date] = $amount;
            $funds[$fundId]['total'] += $amount;
        }
        sort($dates);

        // Most money first, as in getYtdByFund, so the legend order matches the
        // payments-by-fund table.
        uasort($funds, static fn (array $a, array $b): int => $b['total'] <=> $a['total'] ?: $a['fundId'] <=> $b['fundId']);

        $series = [];
        foreach ($funds as $fund) {
            $series[] = [
                'fundId' => $fund['fundId'],
                'name'   => $fund['name'],
                'data'   => array_map(static fn (string $date): float => $fund['byDate'][$date] ?? 0.0, $dates),
            ];
        }

        return ['dates' => $dates, 'funds' => $series];
    }

    /**
     * Get Year-to-Date pledge total for a fiscal year (or all time when dates are null).
     *
     * @param string|null $fyStartDate Fiscal year start date; null = all time
     * @param string|null $fyEndDate   Fiscal year end date;   null = all time
     * @return float|null
     */
    public function getYtdPledgeTotal(?string $fyStartDate = null, ?string $fyEndDate = null): ?float
    {
        $query = PledgeQuery::create()
            ->filterByPledgeOrPayment('Pledge');
        if ($fyStartDate !== null && $fyEndDate !== null) {
            $query->filterByDate(['min' => $fyStartDate, 'max' => $fyEndDate]);
        }
        return $query
            ->addAsColumn('TotalAmount', 'SUM(' . PledgeTableMap::COL_PLG_AMOUNT . ')')
            ->select(['TotalAmount'])
            ->findOne();
    }

    /**
     * Get Year-to-Date payment count for a fiscal year (or all time when dates are null).
     *
     * @param string|null $fyStartDate Fiscal year start date; null = all time
     * @param string|null $fyEndDate   Fiscal year end date;   null = all time
     * @return int
     */
    public function getYtdPaymentCount(?string $fyStartDate = null, ?string $fyEndDate = null): int
    {
        $query = PledgeQuery::create()
            ->filterByPledgeOrPayment('Payment');
        if ($fyStartDate !== null && $fyEndDate !== null) {
            $query->filterByDate(['min' => $fyStartDate, 'max' => $fyEndDate]);
        }
        return $query->count();
    }

    /**
     * Count of donors for a fiscal year (or all time when dates are null): each
     * family once, plus each person who gave with no family. Anonymous gifts are not counted.
     *
     * @param string|null $fyStartDate Fiscal year start date; null = all time
     * @param string|null $fyEndDate   Fiscal year end date;   null = all time
     */
    public function getYtdDonorFamilyCount(?string $fyStartDate = null, ?string $fyEndDate = null): int
    {
        $payments = function () use ($fyStartDate, $fyEndDate): PledgeQuery {
            $query = PledgeQuery::create()->filterByPledgeOrPayment(Pledge::TYPE_PAYMENT);
            if ($fyStartDate !== null && $fyEndDate !== null) {
                $query->filterByDate(['min' => $fyStartDate, 'max' => $fyEndDate]);
            }

            return $query;
        };
        $families = $payments()->filterByFamId(null, Criteria::ISNOTNULL)->distinct()->select(['FamId'])->find();
        $peopleWithoutFamily = $payments()->filterByFamId(null, Criteria::ISNULL)->filterByPerId(null, Criteria::ISNOTNULL)
            ->distinct()->select(['PerId'])->find();

        return count($families) + count($peopleWithoutFamily);
    }

    /**
     * The deposit in hand: the session's open deposit, else the newest open deposit.
     * A closed session deposit is returned only when no deposit is open.
     *
     * @return Deposit|null
     */
    public function getCurrentDeposit(): ?Deposit
    {
        $currentDepositId = FinanceSessionService::selectedDepositId();
        $deposit = $currentDepositId ? DepositQuery::create()->findOneById($currentDepositId) : null;
        if ($deposit !== null && !$deposit->getClosed()) {
            return $deposit;
        }

        // A treasurer with no deposit in hand continues the newest open one.
        return DepositQuery::create()->filterByClosed(false)->orderByDate(Criteria::DESC)->orderById(Criteria::DESC)->findOne() ?? $deposit;
    }

    /**
     * Get current deposit ID from session.
     *
     * @return int|null
     */
    public function getCurrentDepositId(): ?int
    {
        return $this->getCurrentDeposit()?->getId();
    }

    /**
     * Get all dashboard data in a single call.
     *
     * - null  → current fiscal year (backward-compatible default for callers with no opinion)
     * - 0     → "All Time": no date-range filter on stats or recent-deposits
     * - n > 0 → specific fiscal year n
     *
     * @param int|null $fyid Fiscal year ID (null = current FY, 0 = All Time, >0 = specific FY)
     * @return array Dashboard data including fiscal year info, statistics, and deposits
     */
    public function getDashboardData(?int $fyid = null, ?int $days = null): array
    {
        $allTime    = ($fyid === 0 && $days === null);
        $actualFyid = $allTime
            ? null
            : (($fyid !== null && $fyid > 0) ? $fyid : FiscalYearUtils::getCurrentFiscalYearId());

        if ($days !== null) {
            $fiscalYear = [
                'startDate' => DateTimeUtils::getRelativeDate("-{$days} days"),
                'endDate' => DateTimeUtils::getRelativeDate('today'),
                'label' => $days === 365 ? gettext('Last 12 months') : sprintf(gettext('Last %d days'), $days),
                'month' => 1,
            ];
        } else {
            $fiscalYear = $allTime
                ? ['startDate' => null, 'endDate' => null, 'label' => gettext('All Time'), 'month' => 1]
                : FiscalYearUtils::getFiscalYearDatesById($actualFyid);
        }

        $depositStats        = $this->getDepositStatistics();
        $currentDeposit      = $this->getCurrentDeposit();
        $donationFundService = new DonationFundService();
        $activeFunds         = $donationFundService->getAll();

        return [
            'fiscalYear'       => $fiscalYear,
            'selectedFyid'     => $allTime ? 0 : $actualFyid,
            'days'             => $days,
            'availableYears'   => $this->getAvailablePledgeFiscalYears(),
            'currentFyid'      => FiscalYearUtils::getCurrentFiscalYearId(),
            'depositStats'     => $depositStats,
            'recentDeposits'   => $this->getRecentDeposits(5),
            'activeFunds'      => $activeFunds,
            'activeFundCount'  => $activeFunds->count(),
            'totalFundCount'   => $donationFundService->getCount(),
            'paymentsByFund'   => $this->getYtdByFund($fiscalYear['startDate'], $fiscalYear['endDate']),
            'ytdPaymentTotal'  => $this->getYtdPaymentTotal($fiscalYear['startDate'], $fiscalYear['endDate']),
            'ytdPledgeTotal'   => $this->getYtdPledgeTotal($fiscalYear['startDate'], $fiscalYear['endDate']),
            'ytdPaymentCount'  => $this->getYtdPaymentCount($fiscalYear['startDate'], $fiscalYear['endDate']),
            'ytdDonorFamilies' => $this->getYtdDonorFamilyCount($fiscalYear['startDate'], $fiscalYear['endDate']),
            'currentDeposit'   => $currentDeposit,
            'currentDepositId' => $currentDeposit?->getId(),
        ];
    }

    /**
     * Get distinct statement years (GivingStatementService::yearForDate) with payments for a specific family.
     *
     * Returns years in descending order (most recent first), limited to $maxYears.
     * Pass 0 for $maxYears for no limit.
     *
     * @param int $familyId
     * @param int $maxYears Maximum years to return (0 = no limit)
     * @return int[] Array of 4-digit calendar years
     */
    public function getFamilyPaymentYears(int $familyId, int $maxYears = 5): array
    {
        AuthService::requireUserGroupMembership('bFinance');

        $payments = PledgeQuery::create()
            ->filterByFamId($familyId)
            ->filterByPledgeOrPayment('Payment')
            ->filterByDate(DateTimeUtils::getTodayDate(), Criteria::LESS_EQUAL)
            ->find();

        $years = [];
        $currentYear = GivingStatementService::currentYear();
        foreach ($payments as $payment) {
            $endYear = GivingStatementService::yearForDate($payment->getDate('Y-m-d'));
            if ($endYear > 1990 && $endYear <= $currentYear) {
                $years[$endYear] = true;
            }
        }
        $years = array_keys($years);
        rsort($years);

        return $maxYears > 0 ? array_slice($years, 0, $maxYears) : $years;
    }
}
