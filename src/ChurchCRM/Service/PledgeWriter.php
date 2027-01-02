<?php

namespace ChurchCRM\Service;

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\PledgeGroupInput;
use ChurchCRM\model\ChurchCRM\DepositQuery;
use ChurchCRM\model\ChurchCRM\DonationFundQuery;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\FinanceAuditQuery;
use ChurchCRM\model\ChurchCRM\CanadianGiftSourceQuery;
use ChurchCRM\model\ChurchCRM\Map\PledgeTableMap;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\Pledge;
use ChurchCRM\model\ChurchCRM\PledgeQuery;
use ChurchCRM\Plugin\Hook\HookManager;
use ChurchCRM\Plugin\Hooks;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\FiscalYearUtils;
use ChurchCRM\Utils\LoggerUtils;
use ChurchCRM\Utils\TransactionConflict;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;

/**
 * The one writer of pledge_plg rows, for office entry and the Member Portal.
 *
 * It needs no session: the acting person is passed in and recorded on every row
 * and in the finance audit log. A group's rows keep their ids when it is edited,
 * so one pledge has one history. Rules every caller shares:
 * - a pledge never carries a deposit;
 * - each row's amount is between 0.01 and MAX_AMOUNT (plg_amount is decimal(8,2));
 * - each row's non-deductible part is between 0 and its amount, so a statement's deductible stays inside the gift;
 * - the fiscal year is the caller's, or the one the date falls in;
 * - a group key is never reused, so its audit history belongs to one group.
 *
 * Hooks fire after the commit: DONATION_RECEIVED once per new row and
 * GIFT_RECORDED once per new payment group. Inside a caller's open transaction
 * they wait until the caller calls releaseHooks() after its commit.
 */
final class PledgeWriter
{
    public const float MAX_AMOUNT = 999999.99;

    public const int MAX_PROBLEM_NOTE = 200;

    /** Entries on different funds can lock the same group-key gap, so creations deadlock more than once. */
    private const int CREATE_ATTEMPTS = 5;

    private readonly FinanceAuditService $audit;

    /** @var list<\Closure(): void> */
    private array $heldHooks = [];

    public function __construct(private readonly int $actorPersonId)
    {
        $this->audit = new FinanceAuditService();
    }

    public static function forCurrentUser(): self
    {
        return new self((int) AuthenticationManager::getCurrentUser()->getId());
    }

    /**
     * The family a person's gift is credited to: null for someone with no family
     * (person_per.per_fam_ID stores NULL for "none").
     */
    public static function familyOf(Person $person): ?int
    {
        return $person->getFamId();
    }

    /**
     * Locks the person credited with a gift, family first and then person as
     * person deletion and note writes do, so the credit and a deletion of that
     * person never interleave. The acting person, when given, is locked with the
     * donor (FinanceAuditService::lockActor() has the order). Call inside the write transaction.
     *
     * @return ?int the person's family
     *
     * @throws \UnexpectedValueException when the person or the acting person does not exist
     */
    public static function lockDonor(int $personId, ConnectionInterface $con, int $actorPersonId = 0): ?int
    {
        $person = PersonQuery::create()->filterById($personId)->select(['Id', 'FamId'])->findOne($con);
        if ($person === null) {
            throw new \UnexpectedValueException(gettext('Person not found'));
        }
        PersonDeletionService::lockFamily((int) $person['FamId'], $con);
        PersonDeletionService::lockPeople([$personId, $actorPersonId], $con);
        $locked = PersonQuery::create()->filterById($personId)->lockForUpdate()->select(['Id', 'FamId'])->findOne($con);
        if ($locked === null) {
            throw new \UnexpectedValueException(gettext('Person not found'));
        }
        // The family lock taken is the one read before the person lock: a move
        // in between leaves the new family unlocked, so the write starts over.
        $familyId = (int) $locked['FamId'];
        if ($familyId !== (int) $person['FamId']) {
            throw new \UnexpectedValueException(gettext('This person just moved to another family. Try again.'));
        }
        FinanceAuditService::lockActor($actorPersonId, $con);

        return $familyId > 0 ? $familyId : null;
    }

    /**
     * @param bool $historical an imported gift: recorded and audited, but it fires no hooks
     */
    public function create(PledgeGroupInput $input, bool $historical = false): string
    {
        $this->validate($input);
        $con = $this->connection();
        $callerTransaction = $con->inTransaction();

        /** @var Pledge[] $rows */
        $rows = [];
        $groupKey = TransactionConflict::retry($con, function () use ($input, $con, &$rows, $historical): string {
            $input = clone $input;
            $rows = [];
            $this->resolveDonor($input, $con);
            self::requireGiver($input);
            if ($input->type === Pledge::TYPE_PAYMENT && $input->depositId !== null && !$historical
                && self::anyDepositClosed([$input->depositId], $con, mustExist: true)) {
                throw new \DomainException(gettext('Cannot add a payment to a closed deposit'));
            }
            $groupKey = $this->generateGroupKeys([$input], $con)[0];
            $rows = $this->insertGroup($input, $groupKey, $con);

            return $groupKey;
        }, self::CREATE_ATTEMPTS);

        if (!$historical) {
            $isPayment = $input->type === Pledge::TYPE_PAYMENT;
            $this->dispatch($callerTransaction, function () use ($rows, $isPayment, $groupKey): void {
                $this->announce($rows);
                if ($isPayment) {
                    HookManager::doAction(Hooks::GIFT_RECORDED, $groupKey, $rows);
                }
            });
        }

        return $groupKey;
    }

    /**
     * Imported family gifts without check or authorization numbers, written together:
     * recorded and audited, but they fire no hooks.
     * The family, fund and group-key checks run once for the whole list.
     *
     * @param list<PledgeGroupInput> $inputs
     * @return int the rows written
     */
    public function createHistorical(array $inputs): int
    {
        if ($inputs === []) {
            return 0;
        }
        $this->validate(...$inputs);
        $con = $this->connection();

        return TransactionConflict::retry($con, function () use ($inputs, $con): int {
            $familyIds = [];
            foreach ($inputs as $input) {
                // Typed numbers would need the database's collation to tell two keys of one batch apart.
                if ($input->familyId === null || $input->personGiven || $input->checkNo !== null || $input->autId !== null) {
                    throw new \InvalidArgumentException('A historical batch holds unnumbered family gifts only');
                }
                $input->personId = null;
                $familyIds[$input->familyId] = true;
            }
            $familyIds = array_keys($familyIds);
            sort($familyIds);
            if (FamilyQuery::create()->filterById($familyIds)->orderById()->lockForUpdate()->select(['Id'])->find($con)->count() !== count($familyIds)) {
                throw new \UnexpectedValueException(gettext('Family not found'));
            }
            FinanceAuditService::lockActor($this->actorPersonId, $con);
            $rows = 0;
            foreach ($this->generateGroupKeys($inputs, $con) as $i => $groupKey) {
                $rows += count($this->insertGroup($inputs[$i], $groupKey, $con));
            }

            return $rows;
        }, self::CREATE_ATTEMPTS);
    }

    /**
     * Rewrites a group in place: a fund already in the group keeps its row, an
     * added fund gets a new row with the same key, a fund left out is deleted.
     * An allocation that names its row id updates that row; one without an id
     * takes the next remaining row of its fund, in id order. A group flagged as a
     * problem stays flagged on every row it keeps or adds.
     *
     * @throws \InvalidArgumentException when the group does not exist
     * @throws \DomainException when the group's deposit or the deposit it would move to is closed
     * @throws \UnexpectedValueException when a row id is not a row of this fund in the group
     */
    public function replace(string $groupKey, PledgeGroupInput $input): void
    {
        $this->validate($input);
        $con = $this->connection();
        $callerTransaction = $con->inTransaction();

        /** @var Pledge[] $added */
        $added = [];
        TransactionConflict::retry($con, function () use ($groupKey, $input, $con, &$added): void {
            $input = clone $input;
            $added = [];
            $sentFamily = $input->familyId;
            if ($input->personGiven && $input->personId !== null) {
                $input->familyId = null;
            }
            $this->resolveDonor($input, $con);
            $existing = PledgeQuery::create()->filterByGroupKey($groupKey)->orderById()->lockForUpdate()->find($con);
            if ($existing->count() === 0) {
                throw new \InvalidArgumentException('Pledge group not found');
            }
            $input->importBatchId ??= $existing->getFirst()?->getImportBatchId();
            $sourceDeposits = PledgeQuery::create()->filterByGroupKey($groupKey)->lockForUpdate()->select(['DepId'])->find($con)->toArray();
            $sourceDeposits = array_map(intval(...), $sourceDeposits);
            if (self::anyDepositClosed($sourceDeposits, $con)) {
                throw new \DomainException(gettext('Cannot edit a payment in a closed deposit'));
            }
            // An upgraded database can hold a payment whose deposit is gone; it stays editable where it is.
            if ($input->depositId !== null
                && self::anyDepositClosed([$input->depositId], $con, mustExist: !in_array($input->depositId, $sourceDeposits, true))) {
                throw new \DomainException(gettext('Cannot add a payment to a closed deposit'));
            }

            $before = array_map(FinanceAuditService::snapshotRow(...), iterator_to_array($existing));
            $problem = array_any(iterator_to_array($existing), static fn (Pledge $row): bool => (bool) $row->getProblem());
            if (!$input->personGiven) {
                $this->keepDonor($input, $existing->getFirst());
            } elseif ($input->personId !== null) {
                $this->keepRecordedFamily($input, $sentFamily, $existing->getFirst());
            }
            if (!$input->familyGiven && $input->personId === null) {
                $recordedFamily = $existing->getFirst()->getFamId();
                $input->familyId = $recordedFamily === null ? null : (int) $recordedFamily;
            }
            self::requireGiver($input);
            $byId = [];
            foreach ($existing as $row) {
                $byId[(int) $row->getId()] = $row;
            }
            $withoutId = [];
            foreach ($input->funds as $fund) {
                $rowId = $fund['rowId'] ?? null;
                if ($rowId === 0) {
                    $added[] = $this->insertRow($input, $fund, $groupKey, $con, $problem);
                    continue;
                }
                if ($rowId === null) {
                    $withoutId[] = $fund;
                    continue;
                }
                $row = $byId[$rowId] ?? null;
                if ($row === null || (int) $row->getFundId() !== $fund['fundId']) {
                    throw new \UnexpectedValueException(gettext('A fund allocation does not belong to this payment.'));
                }
                unset($byId[$rowId]);
                $this->updateRow($row, $input, $fund, $problem, $con);
            }
            $byFund = [];
            foreach ($byId as $row) {
                $byFund[(int) $row->getFundId()][] = $row;
            }

            foreach ($withoutId as $fund) {
                $row = isset($byFund[$fund['fundId']]) ? array_shift($byFund[$fund['fundId']]) : null;
                if ($row === null) {
                    $added[] = $this->insertRow($input, $fund, $groupKey, $con, $problem);
                    continue;
                }
                $this->updateRow($row, $input, $fund, $problem, $con);
            }
            foreach ($byFund as $unmatched) {
                foreach ($unmatched as $removed) {
                    $removed->delete($con);
                }
            }

            $this->audit->record(
                self::auditAction($input->type, 'update'),
                FinanceAuditService::ENTITY_PLEDGE_GROUP,
                $groupKey,
                $before,
                $this->audit->snapshotGroup($groupKey, $con),
                $this->actorPersonId,
                $con
            );
        });

        $this->dispatch($callerTransaction, fn () => $this->announce($added));
    }

    /**
     * Puts payments that are on no deposit on an open deposit, all or none. Each payment
     * keeps every other field and gets its own update entry in the finance audit log.
     *
     * @param list<string> $groupKeys
     * @return int the payments added
     *
     * @throws \UnexpectedValueException when the list is empty, or names a pledge or an imported payment
     * @throws \InvalidArgumentException when the deposit or a payment does not exist
     * @throws \DomainException when the deposit is closed or a payment is already on a deposit
     */
    public function addToDeposit(int $depositId, array $groupKeys): int
    {
        $groupKeys = array_values(array_unique(array_map(strval(...), $groupKeys)));
        sort($groupKeys);
        if ($groupKeys === [] || in_array('', $groupKeys, true)) {
            throw new \UnexpectedValueException(gettext('Choose at least one payment.'));
        }
        $con = $this->connection();

        return TransactionConflict::retry($con, function () use ($depositId, $groupKeys, $con): int {
            FinanceAuditService::lockActor($this->actorPersonId, $con);
            $deposit = DepositQuery::create()->filterById($depositId)->lockForShare()->select(['Id', 'Closed'])->findOne($con);
            if ($deposit === null) {
                throw new \InvalidArgumentException(gettext('Deposit not found'));
            }
            if ((bool) $deposit['Closed']) {
                throw new \DomainException(gettext('Cannot add a payment to a closed deposit'));
            }

            $byKey = [];
            foreach (PledgeQuery::create()->filterByGroupKey($groupKeys)->orderById()->lockForUpdate()->find($con) as $row) {
                $byKey[(string) $row->getGroupKey()][] = $row;
            }
            foreach ($groupKeys as $groupKey) {
                $rows = $byKey[$groupKey] ?? [];
                if ($rows === []) {
                    throw new \InvalidArgumentException(gettext('Payment not found'));
                }
                if (array_any($rows, static fn (Pledge $row): bool => $row->getPledgeOrPayment() !== Pledge::TYPE_PAYMENT)) {
                    throw new \UnexpectedValueException(gettext('A pledge cannot be added to a deposit.'));
                }
                if (array_any($rows, static fn (Pledge $row): bool => $row->getImportBatchId() !== null)) {
                    throw new \UnexpectedValueException(gettext('Imported payments cannot be added to a deposit.'));
                }
                if (array_any($rows, static fn (Pledge $row): bool => (int) $row->getDepId() > 0)) {
                    throw new \DomainException(gettext('This payment is already on a deposit.'));
                }
            }

            foreach ($groupKeys as $groupKey) {
                $before = array_map(FinanceAuditService::snapshotRow(...), $byKey[$groupKey]);
                foreach ($byKey[$groupKey] as $row) {
                    $row->setDepId($depositId)
                        ->setDateLastEdited(date('Y-m-d'))
                        ->setEditedBy($this->actorPersonId)
                        ->save($con);
                }
                $this->audit->record(
                    self::auditAction(Pledge::TYPE_PAYMENT, 'update'),
                    FinanceAuditService::ENTITY_PLEDGE_GROUP,
                    $groupKey,
                    $before,
                    array_map(FinanceAuditService::snapshotRow(...), $byKey[$groupKey]),
                    $this->actorPersonId,
                    $con
                );
            }

            return count($groupKeys);
        });
    }

    /**
     * Runs the hooks held back while the caller's transaction was open. Call it
     * only after that transaction commits.
     */
    public function releaseHooks(): void
    {
        $held = $this->heldHooks;
        $this->heldHooks = [];
        foreach ($held as $hooks) {
            $hooks();
        }
    }

    /**
     * @throws \InvalidArgumentException when the group does not exist
     * @throws \DomainException when a row of the group is on a closed deposit
     */
    public function delete(string $groupKey): void
    {
        $con = $this->connection();
        $con->transaction(function () use ($groupKey, $con): void {
            FinanceAuditService::lockActor($this->actorPersonId, $con);
            PledgeQuery::create()->filterByGroupKey($groupKey)->lockForUpdate()->find($con);
            $before = $this->audit->snapshotGroup($groupKey, $con);
            if ($before === []) {
                throw new \InvalidArgumentException('Pledge group not found');
            }
            $onClosedDeposit = PledgeQuery::create()
                ->filterByGroupKey($groupKey)
                ->useDepositQuery()
                    ->filterByClosed(true)
                ->endUse()
                ->exists($con);
            if ($onClosedDeposit) {
                throw new \DomainException(gettext('Cannot delete a payment from a closed deposit'));
            }
            PledgeQuery::create()->filterByGroupKey($groupKey)->delete($con);
            $this->audit->record(
                self::auditAction((string) $before[0]['type'], 'delete'),
                FinanceAuditService::ENTITY_PLEDGE_GROUP,
                $groupKey,
                $before,
                null,
                $this->actorPersonId,
                $con
            );
        });
    }

    /**
     * Clears the problem flag on every fund row of a payment, with a note on what was checked.
     * It changes no amount and no deposit total, so a payment on a closed deposit clears too.
     *
     * @throws \UnexpectedValueException when the note is blank or longer than MAX_PROBLEM_NOTE
     * @throws \InvalidArgumentException when no payment has this group key
     * @throws \DomainException when the payment is not flagged
     */
    public function clearProblem(string $groupKey, string $note): void
    {
        // A note made only of Unicode spaces (NBSP, BOM) is blank too.
        $note = mb_trim(str_replace("\u{FEFF}", '', $note));
        if ($note === '') {
            throw new \UnexpectedValueException(gettext('Enter what you checked before clearing the problem flag.'));
        }
        if (mb_strlen($note) > self::MAX_PROBLEM_NOTE) {
            throw new \UnexpectedValueException(sprintf(gettext('The note must be %d characters or fewer.'), self::MAX_PROBLEM_NOTE));
        }
        $con = $this->connection();
        TransactionConflict::retry($con, function () use ($groupKey, $note, $con): void {
            FinanceAuditService::lockActor($this->actorPersonId, $con);
            $rows = PledgeQuery::create()
                ->filterByGroupKey($groupKey)
                ->filterByPledgeOrPayment(Pledge::TYPE_PAYMENT)
                ->orderById()
                ->lockForUpdate()
                ->find($con);
            if ($rows->count() === 0) {
                throw new \InvalidArgumentException('Payment not found');
            }
            $flaggedFundIds = [];
            foreach ($rows as $row) {
                if ((bool) $row->getProblem()) {
                    $flaggedFundIds[(int) $row->getFundId()] = true;
                }
            }
            if ($flaggedFundIds === []) {
                throw new \DomainException(gettext('This payment is not flagged as a problem.'));
            }
            $fundNames = DonationFundQuery::create()
                ->filterById(array_keys($flaggedFundIds))
                ->orderByOrder()
                ->select(['Name'])
                ->find($con)
                ->getData();
            PledgeQuery::create()->filterByGroupKey($groupKey)->filterByPledgeOrPayment(Pledge::TYPE_PAYMENT)->update(['Problem' => false], $con);
            $this->audit->record(
                'payment.problem-clear',
                FinanceAuditService::ENTITY_PLEDGE_GROUP,
                $groupKey,
                ['problem' => true, 'flaggedFunds' => array_map(strval(...), $fundNames)],
                ['problem' => false, 'note' => $note],
                $this->actorPersonId,
                $con
            );
        });
        LoggerUtils::getAppLogger()->info('Payment problem flag cleared');
    }

    /**
     * @throws \UnexpectedValueException with a message for the user
     */
    private function validate(PledgeGroupInput ...$inputs): void
    {
        $fundIds = [];
        foreach ($inputs as $input) {
            if (!in_array($input->type, [Pledge::TYPE_PLEDGE, Pledge::TYPE_PAYMENT], true)) {
                throw new \UnexpectedValueException(gettext("Type must be 'Pledge' or 'Payment'"));
            }
            if ($input->type === Pledge::TYPE_PLEDGE && $input->depositId !== null) {
                throw new \UnexpectedValueException(gettext('A pledge cannot be added to a deposit.'));
            }
            if ($input->method === 'TRANSFER' && mb_strlen($input->transferReference ?? '') > 255) {
                throw new \UnexpectedValueException(gettext('Transfer reference must be 255 characters or fewer.'));
            }
            if ($input->method === Pledge::METHOD_GIFT_IN_KIND) {
                self::validateGiftInKind($input);
            }
            if (DateTimeUtils::parseIsoDate($input->date, 1) === '') {
                throw new \UnexpectedValueException(gettext('Invalid Date'));
            }
            if ($input->funds === []) {
                throw new \UnexpectedValueException(gettext('At least one fund must have a non-zero amount.'));
            }
            foreach ($input->funds as $fund) {
                $fundIds[$fund['fundId']] = true;
            }
        }
        if (DonationFundQuery::create()->filterById(array_keys($fundIds))->count() !== count($fundIds)) {
            throw new \UnexpectedValueException(gettext('Must select a valid fund'));
        }
        foreach ($inputs as $input) {
            foreach ($input->funds as $fund) {
                if ($fund['amount'] < 0.01 || $fund['amount'] > self::MAX_AMOUNT) {
                    throw new \UnexpectedValueException(sprintf(gettext('Each amount must be between %s and %s.'), '0.01', number_format(self::MAX_AMOUNT, 2)));
                }
                if ($fund['nonDeductible'] < 0 || round($fund['nonDeductible'], 2) > round($fund['amount'], 2)) {
                    throw new \UnexpectedValueException(gettext('The non-deductible amount must be between 0 and the fund amount.'));
                }
            }
        }
    }

    /**
     * A gift in kind is one item: a payment to one fund that says what was given, with nothing
     * given back, since its statement says the church provided no goods or services in return.
     *
     * @throws \UnexpectedValueException
     */
    private static function validateGiftInKind(PledgeGroupInput $input): void
    {
        if ($input->type !== Pledge::TYPE_PAYMENT) {
            throw new \UnexpectedValueException(gettext('Only a payment can be a gift in kind.'));
        }
        if (count($input->funds) !== 1) {
            throw new \UnexpectedValueException(gettext('A gift in kind goes to one fund only.'));
        }
        if (trim($input->funds[0]['comment']) === '') {
            throw new \UnexpectedValueException(gettext('Describe what was given.'));
        }
        if (round($input->funds[0]['nonDeductible'], 2) !== 0.0) {
            throw new \UnexpectedValueException(gettext('A gift in kind has no non-deductible amount.'));
        }
    }

    /**
     * Reads the deposits with a share lock. A locking read sees a close committed while this write
     * waited on an earlier lock, though the transaction's snapshot may predate it, and the lock keeps
     * the deposits from closing until this write commits.
     *
     * @param list<int> $depositIds
     *
     * @throws \UnexpectedValueException when $mustExist and a deposit is gone
     */
    private static function anyDepositClosed(array $depositIds, ConnectionInterface $con, bool $mustExist = false): bool
    {
        $depositIds = array_values(array_unique(array_filter($depositIds, static fn (int $id): bool => $id > 0)));
        if ($depositIds === []) {
            return false;
        }
        $deposits = DepositQuery::create()->filterById($depositIds)->orderById()->lockForShare()->select(['Id', 'Closed'])->find($con);
        if ($mustExist && $deposits->count() !== count($depositIds)) {
            throw new \UnexpectedValueException(gettext('Deposit not found'));
        }
        foreach ($deposits as $deposit) {
            if ((bool) $deposit['Closed']) {
                return true;
            }
        }

        return false;
    }

    /**
     * A pledge is a promise someone made: with no family or person, nothing can be followed up.
     *
     * @throws \UnexpectedValueException
     */
    private static function requireGiver(PledgeGroupInput $input): void
    {
        if ($input->type === Pledge::TYPE_PLEDGE && $input->familyId === null && $input->personId === null) {
            throw new \UnexpectedValueException(gettext('Choose who made this pledge.'));
        }
        if ($input->familyId !== null && !FamilyQuery::create()->filterById($input->familyId)->exists()) {
            throw new \UnexpectedValueException(gettext('Family not found'));
        }
    }

    /**
     * A chosen person brings their family; a family sent with them must be that family.
     *
     * @throws \UnexpectedValueException
     */
    private function resolveDonor(PledgeGroupInput $input, ConnectionInterface $con): void
    {
        $family = $this->lockParties($input, $con);
        if (!$input->personGiven || $input->personId === null) {
            $input->personId = null;

            return;
        }
        if ($input->familyId !== null && $input->familyId !== $family) {
            throw new \UnexpectedValueException(gettext('The person giving is not in that family.'));
        }
        $input->familyId = $family;
    }

    /**
     * Takes the locks a write of this input needs before any pledge row: the family credited,
     * then the donor and the acting person (FinanceAuditService::lockActor() has the order).
     * A caller that locks the group's rows before replace() calls this first.
     *
     * @return ?int the donor's family when a person is credited, otherwise null
     *
     * @throws \UnexpectedValueException when the donor or the acting person does not exist
     */
    public function lockParties(PledgeGroupInput $input, ConnectionInterface $con): ?int
    {
        if (!$input->personGiven || $input->personId === null) {
            // Lock the family before its pledge rows, as a family merge does, so a gift cannot
            // land on a family the merge is removing; requireGiver() then finds it gone.
            PersonDeletionService::lockFamily((int) $input->familyId, $con);
            FinanceAuditService::lockActor($this->actorPersonId, $con);

            return null;
        }

        return self::lockDonor($input->personId, $con, $this->actorPersonId);
    }

    /**
     * An edit that names the person a group is already credited to keeps the
     * family the gift was recorded in, even after the person moved: only the
     * family-change move takes this year's gifts to the new family.
     */
    private function keepRecordedFamily(PledgeGroupInput $input, ?int $sentFamily, Pledge $current): void
    {
        $recordedFamily = $current->getFamId() === null ? null : (int) $current->getFamId();
        $sameGiver = $current->getPerId() !== null && (int) $current->getPerId() === $input->personId;
        if ($sameGiver && ($sentFamily === null || $sentFamily === $recordedFamily)) {
            $input->familyId = $recordedFamily;
        } elseif ($sentFamily !== null && $sentFamily !== $input->familyId) {
            throw new \UnexpectedValueException(gettext('The person giving is not in that family.'));
        }
    }

    /**
     * An edit that does not say who gave keeps the person, so fixing a check
     * number never turns a person's gift into a family or anonymous one.
     *
     * @throws \UnexpectedValueException when the edit moves a person's gift to another family
     */
    private function keepDonor(PledgeGroupInput $input, Pledge $current): void
    {
        $input->personId = $current->getPerId() === null ? null : (int) $current->getPerId();
        if ($input->personId === null) {
            return;
        }
        $currentFamily = $current->getFamId() === null ? null : (int) $current->getFamId();
        $input->familyId ??= $currentFamily;
        if ($input->familyId !== $currentFamily) {
            throw new \UnexpectedValueException(gettext('This gift is credited to a person. Change who gave it to move it to another family.'));
        }
    }

    /**
     * @param array{fundId: int, amount: float, nonDeductible: float, comment: string, installmentAmount: ?float, rowId?: ?int} $fund
     */
    private function insertRow(PledgeGroupInput $input, array $fund, string $groupKey, ConnectionInterface $con, bool $problem = false): Pledge
    {
        $row = new Pledge();
        $row->setGroupKey($groupKey);
        $this->keepProblem($this->fillRow($row, $input, $fund), $problem)->save($con);

        return $row;
    }

    /** The problem flag belongs to the whole group: an edit never clears it. */
    private function keepProblem(Pledge $row, bool $problem): Pledge
    {
        return $problem ? $row->setProblem(true) : $row;
    }

    private function updateRow(Pledge $row, PledgeGroupInput $input, array $fund, bool $problem, ConnectionInterface $con): void
    {
        $before = CanadianGiftReviewService::fingerprint($row);
        $this->keepProblem($this->fillRow($row, $input, $fund), $problem);
        $row->save($con);
        if ($before !== CanadianGiftReviewService::fingerprint($row)) {
            CanadianGiftSourceQuery::create()->filterByPaymentId($row->getId())->delete($con);
        }
    }

    /**
     * @param array{fundId: int, amount: float, nonDeductible: float, comment: string, installmentAmount: ?float, rowId?: ?int} $fund
     */
    private function fillRow(Pledge $row, PledgeGroupInput $input, array $fund): Pledge
    {
        return $row
            ->setPledgeOrPayment($input->type)
            ->setFamId($input->familyId)
            ->setPerId($input->personId)
            ->setFyId($input->fyId ?? FiscalYearUtils::getFiscalYearIdForDate($input->date))
            ->setDate($input->date)
            ->setFundId($fund['fundId'])
            ->setAmount(round($fund['amount'], 2))
            ->setNondeductible(round($fund['nonDeductible'], 2))
            ->setComment($fund['comment'])
            ->setMethod($input->method)
            ->setSchedule($input->schedule)
            ->setCheckNo(in_array($input->method, ['TRANSFER', Pledge::METHOD_GIFT_IN_KIND], true) ? null : $input->checkNo)
            ->setTransferReference($input->method === 'TRANSFER' && $input->transferReference !== '' ? $input->transferReference : null)
            ->setScanString($input->scanString)
            ->setAutId(in_array($input->method, ['TRANSFER', Pledge::METHOD_GIFT_IN_KIND], true) ? 0 : ($input->autId ?? 0))
            ->setDepId($input->type === Pledge::TYPE_PLEDGE ? null : $input->depositId)
            ->setInstallmentAmount($input->firstInstallment === null || $fund['installmentAmount'] === null ? null : round($fund['installmentAmount'], 2))
            ->setFirstInstallment($input->firstInstallment)
            ->setLastInstallment($input->lastInstallment)
            ->setDateLastEdited(date('Y-m-d'))
            ->setEditedBy($this->actorPersonId)
            ->setImportBatchId($input->importBatchId);
    }

    /** @return Pledge[] */
    private function insertGroup(PledgeGroupInput $input, string $groupKey, ConnectionInterface $con): array
    {
        $rows = [];
        foreach ($input->funds as $fund) {
            $rows[] = $this->insertRow($input, $fund, $groupKey, $con);
        }
        $this->audit->record(
            self::auditAction($input->type, 'create'),
            FinanceAuditService::ENTITY_PLEDGE_GROUP,
            $groupKey,
            null,
            array_map(FinanceAuditService::snapshotRow(...), $rows),
            $this->actorPersonId,
            $con
        );

        return $rows;
    }

    /**
     * method|n|family|fund|date with the lowest n that no row, no audit entry and no other
     * input uses: delete and edit act on every row with the key, and its history must belong to one group.
     *
     * @param array<int, PledgeGroupInput> $inputs
     * @return array<int, string> keyed like $inputs
     */
    private function generateGroupKeys(array $inputs, ConnectionInterface $con): array
    {
        $funds = array_values(array_unique(array_map(static fn (PledgeGroupInput $input): int => (int) $input->funds[0]['fundId'], $inputs)));
        sort($funds);
        // Concurrent creations for one fund queue on its row, and the locking reads
        // below see what the one before committed, so no two groups share a key.
        DonationFundQuery::create()->filterById($funds)->orderById()->lockForUpdate()->find($con);

        $keys = [];
        $taken = [];
        $next = array_fill_keys(array_keys($inputs), 0);
        $pending = array_keys($inputs);
        while ($pending !== []) {
            $candidates = [];
            foreach ($pending as $i) {
                do {
                    $groupKey = self::groupKey($inputs[$i], $next[$i]++);
                } while (isset($taken[$groupKey]));
                $taken[$groupKey] = true;
                $candidates[$groupKey] = $i;
            }
            $used = array_flip([
                ...PledgeQuery::create()->filterByGroupKey(array_keys($candidates))->lockForUpdate()->select('GroupKey')->find($con)->getData(),
                ...FinanceAuditQuery::create()
                    ->filterByEntityType(FinanceAuditService::ENTITY_PLEDGE_GROUP)
                    ->filterByEntityId(array_keys($candidates))
                    ->lockForUpdate()
                    ->select('EntityId')
                    ->find($con)
                    ->getData(),
            ]);
            $pending = [];
            foreach ($candidates as $groupKey => $i) {
                // For one candidate any match is that key: the database ignores case in a check number.
                if (isset($used[$groupKey]) || ($used !== [] && count($candidates) === 1)) {
                    $pending[] = $i;
                } else {
                    $keys[$i] = $groupKey;
                }
            }
        }
        ksort($keys);

        return $keys;
    }

    private static function groupKey(PledgeGroupInput $input, int $n): string
    {
        $prefix = match ($input->method) {
            'TRANSFER'   => 'transfer',
            Pledge::METHOD_GIFT_IN_KIND => 'inkind',
            'CHECK'      => $input->checkNo ?? 'check',
            'BANKDRAFT'  => $input->autId !== null ? (string) $input->autId : 'draft',
            'CREDITCARD' => $input->autId !== null ? (string) $input->autId : 'credit',
            default      => 'cash',
        };

        return implode('|', [$prefix, $n, $input->familyId ?? '', $input->funds[0]['fundId'], $input->date]);
    }

    /**
     * A hook's effects cannot be rolled back, so hooks run only once their rows are committed.
     */
    private function dispatch(bool $callerTransaction, \Closure $hooks): void
    {
        if ($callerTransaction) {
            $this->heldHooks[] = $hooks;

            return;
        }
        $hooks();
    }

    /**
     * @param Pledge[] $rows
     */
    private function announce(array $rows): void
    {
        foreach ($rows as $row) {
            HookManager::doAction(Hooks::DONATION_RECEIVED, $row);
        }
    }

    private static function auditAction(string $type, string $verb): string
    {
        return strtolower($type) . '.' . $verb;
    }

    private function connection(): ConnectionInterface
    {
        return Propel::getWriteConnection(PledgeTableMap::DATABASE_NAME);
    }
}
