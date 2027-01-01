<?php

namespace ChurchCRM\Service;

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\Map\PledgeTableMap;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\Pledge;
use ChurchCRM\model\ChurchCRM\PledgeQuery;
use ChurchCRM\Utils\FiscalYearUtils;
use ChurchCRM\Utils\TransactionConflict;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;

/**
 * The only path that changes who an existing gift or pledge is credited to
 * (#9313, A31, I5). Every change updates the rows in place, keeps
 * plg_EditedBy, and writes one finance audit entry per group.
 */
final readonly class GivingAttributionService
{
    public const string ACTION_CHANGE = 'attribution.change';
    public const string ACTION_FAMILY_MERGE = 'attribution.family-merge';
    public const string ACTION_PERSON_MERGE = 'attribution.person-merge';
    public const string ACTION_FAMILY_CHANGE = 'attribution.family-change';
    public const string ACTION_PERSON_DELETED = 'attribution.person-deleted';

    private FinanceAuditService $audit;

    public function __construct(private int $actorPersonId)
    {
        $this->audit = new FinanceAuditService();
    }

    public static function forCurrentUser(): self
    {
        return new self((int) AuthenticationManager::getCurrentUser()->getId());
    }

    /**
     * Credits every row of a group to a person (their family follows), to a
     * family as a whole, or to no one (anonymous).
     *
     * @throws \InvalidArgumentException when the group does not exist
     * @throws \UnexpectedValueException when the person or family does not exist, they disagree,
     *         or a pledge would be left with no one
     */
    public function reattribute(string $groupKey, ?int $personId, ?int $familyId): void
    {
        $con = $this->connection();
        TransactionConflict::retry($con, function () use ($groupKey, $personId, $familyId, $con): void {
            [$personId, $familyId] = $this->resolve($personId, $familyId, $con);
            $rows = PledgeQuery::create()->filterByGroupKey($groupKey)->orderById()->lockForUpdate()->find($con);
            if ($rows->count() === 0) {
                throw new \InvalidArgumentException('Pledge group not found');
            }
            if ($personId === null && $familyId === null) {
                foreach ($rows as $row) {
                    if ($row->getPledgeOrPayment() === Pledge::TYPE_PLEDGE) {
                        throw new \UnexpectedValueException(gettext('Choose who made this pledge.'));
                    }
                }
            }
            $this->rewrite($groupKey, $rows, self::ACTION_CHANGE, $personId, $familyId, $con);
        });
    }

    /**
     * Moves every row of a family to another, all years, pledges and payments,
     * person credits included: the source family is being merged away.
     *
     * @return int rows moved
     *
     * @throws \UnexpectedValueException when the target family does not exist
     */
    public function moveFamilyDonations(int $fromFamilyId, int $toFamilyId, ?ConnectionInterface $con = null): int
    {
        $con ??= $this->connection();

        return TransactionConflict::retry($con, function () use ($fromFamilyId, $toFamilyId, $con): int {
            // Family row before the pledge rows: the order a family merge and
            // family delete lock, so this write waits instead of deadlocking.
            PersonDeletionService::lockFamily($toFamilyId, $con);
            if (!FamilyQuery::create()->filterById($toFamilyId)->exists($con)) {
                throw new \UnexpectedValueException(gettext('Target family not found'));
            }
            FinanceAuditService::lockActor($this->actorPersonId, $con);
            $rows = PledgeQuery::create()->filterByFamId($fromFamilyId)->orderById()->lockForUpdate()->find($con);
            foreach ($this->byGroup($rows) as $groupKey => $groupRows) {
                $this->rewrite($groupKey, $groupRows, self::ACTION_FAMILY_MERGE, null, $toFamilyId, $con, keepPerson: true);
            }

            return $rows->count();
        });
    }

    /**
     * Moves every pledge and payment credited to a merged duplicate person onto
     * the kept person, across all years, preserving each row's existing family
     * (including NULL), amounts, dates, deposit/receipt links and last-edit fields.
     *
     * @return int rows moved
     */
    public function movePersonDonations(int $duplicatePersonId, int $winnerPersonId, ?ConnectionInterface $con = null): int
    {
        $con ??= $this->connection();

        return TransactionConflict::retry($con, function () use ($duplicatePersonId, $winnerPersonId, $con): int {
            PersonDeletionService::lockPeople([$duplicatePersonId, $winnerPersonId, $this->actorPersonId], $con);
            FinanceAuditService::lockActor($this->actorPersonId, $con);
            $rows = PledgeQuery::create()->filterByPerId($duplicatePersonId)->orderById()->lockForUpdate()->find($con);
            foreach ($this->byGroup($rows) as $groupKey => $groupRows) {
                $before = $this->audit->snapshotGroup($groupKey, $con);
                foreach ($groupRows as $row) {
                    $row->setPerId($winnerPersonId)->save($con);
                }
                $this->audit->record(
                    self::ACTION_PERSON_MERGE,
                    FinanceAuditService::ENTITY_PLEDGE_GROUP,
                    $groupKey,
                    $before,
                    $this->audit->snapshotGroup($groupKey, $con),
                    $this->actorPersonId,
                    $con
                );
            }

            return $rows->count();
        });
    }

    /**
     * The rows D11 lets staff move when a person changes family: payments
     * credited to them in the old family this calendar year, and their own
     * pledges for the current fiscal year. Earlier years stay with the old family.
     *
     * @return Pledge[]
     */
    public function currentYearRowsInFamily(Person $person, int $oldFamilyId, ?ConnectionInterface $con = null): array
    {
        $year = (int) date('Y');
        $payments = PledgeQuery::create()
            ->filterByPerId($person->getId())
            ->filterByFamId($oldFamilyId)
            ->filterByPledgeOrPayment(Pledge::TYPE_PAYMENT)
            ->filterByDate(['min' => $year . '-01-01', 'max' => $year . '-12-31'])
            ->orderById()
            ->find($con);
        $pledges = PledgeQuery::create()
            ->filterByPerId($person->getId())
            ->filterByFamId($oldFamilyId)
            ->filterByPledgeOrPayment(Pledge::TYPE_PLEDGE)
            ->filterByFyId(FiscalYearUtils::getCurrentFiscalYearId())
            ->orderById()
            ->find($con);

        return array_merge(iterator_to_array($payments), iterator_to_array($pledges));
    }

    /**
     * D11: moves currentYearRowsInFamily() to the family staff confirmed, which
     * must still be the person's family once the person is locked.
     *
     * @return int rows moved
     *
     * @throws \UnexpectedValueException when the person is no longer in $newFamilyId
     */
    public function moveCurrentYearToNewFamily(Person $person, int $oldFamilyId, int $newFamilyId): int
    {
        $con = $this->connection();

        return TransactionConflict::retry($con, function () use ($person, $oldFamilyId, $newFamilyId, $con): int {
            if (PledgeWriter::lockDonor((int) $person->getId(), $con, $this->actorPersonId) !== $newFamilyId || $newFamilyId === $oldFamilyId) {
                throw new \UnexpectedValueException(gettext('This person just moved to another family. Try again.'));
            }
            $rows = $this->currentYearRowsInFamily($person, $oldFamilyId, $con);
            foreach ($this->byGroup($rows) as $groupKey => $groupRows) {
                $this->rewrite($groupKey, $groupRows, self::ACTION_FAMILY_CHANGE, (int) $person->getId(), $newFamilyId, $con);
            }

            return count($rows);
        });
    }

    /**
     * Why a person's giving stops their deletion: a payment credited to them
     * with no family would become anonymous. A locking read, so a deletion that
     * holds the person lock sees every credit committed before it.
     */
    public static function deletionBlockedReason(int $personId, ?ConnectionInterface $con = null): ?string
    {
        $count = count(PledgeQuery::create()
            ->filterByPerId($personId)
            ->filterByFamId(null)
            ->filterByPledgeOrPayment(Pledge::TYPE_PAYMENT)
            ->lockForUpdate()
            ->select(['Id'])
            ->find($con));

        return $count === 0 ? null : gettext('This person has gifts recorded with no family. Credit them to someone else before deleting the person.');
    }

    /**
     * Person delete: the family keeps rows recorded in it, and the person's
     * pledges with no family go with them, because a pledge is not a gift.
     */
    public function releaseDeletedPerson(int $personId, ConnectionInterface $con): void
    {
        $rows = PledgeQuery::create()->filterByPerId($personId)->orderById()->lockForUpdate()->find($con);
        foreach ($this->byGroup($rows) as $groupKey => $groupRows) {
            $before = array_map(FinanceAuditService::snapshotRow(...), iterator_to_array($groupRows));
            foreach ($groupRows as $row) {
                if ($row->getFamId() === null) {
                    $row->delete($con);
                } else {
                    $row->setPerId(null)->save($con);
                }
            }
            $after = $this->audit->snapshotGroup($groupKey, $con);
            $this->audit->record(self::ACTION_PERSON_DELETED, FinanceAuditService::ENTITY_PLEDGE_GROUP, $groupKey, $before, $after ?: null, $this->actorPersonId, $con);
        }
    }

    /**
     * Locks the family and person credited, then the acting person, before the group's rows
     * (FinanceAuditService::lockActor() has the order).
     *
     * @return array{0: ?int, 1: ?int}
     */
    private function resolve(?int $personId, ?int $familyId, ConnectionInterface $con): array
    {
        if ($personId !== null) {
            $personFamily = PledgeWriter::lockDonor($personId, $con, $this->actorPersonId);
            if ($familyId !== null && $familyId !== $personFamily) {
                throw new \UnexpectedValueException(gettext('The person giving is not in that family.'));
            }

            return [$personId, $personFamily];
        }
        if ($familyId !== null && FamilyQuery::create()->filterById($familyId)->lockForUpdate()->select(['Id'])->findOne($con) === null) {
            throw new \UnexpectedValueException(gettext('Family not found'));
        }
        FinanceAuditService::lockActor($this->actorPersonId, $con);

        return [null, $familyId];
    }

    /**
     * @param iterable<Pledge> $rows
     */
    private function rewrite(string $groupKey, iterable $rows, string $action, ?int $personId, ?int $familyId, ConnectionInterface $con, bool $keepPerson = false): void
    {
        $before = [];
        foreach ($rows as $row) {
            $before[] = FinanceAuditService::snapshotRow($row);
            if (!$keepPerson) {
                $row->setPerId($personId);
            }
            $row->setFamId($familyId)->save($con);
        }
        $this->audit->record($action, FinanceAuditService::ENTITY_PLEDGE_GROUP, $groupKey, $before, $this->audit->snapshotGroup($groupKey, $con), $this->actorPersonId, $con);
    }

    /**
     * @return array<string, Pledge[]>
     */
    private function byGroup(iterable $rows): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $groups[(string) $row->getGroupKey()][] = $row;
        }

        return $groups;
    }

    private function connection(): ConnectionInterface
    {
        return Propel::getWriteConnection(PledgeTableMap::DATABASE_NAME);
    }
}
