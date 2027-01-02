<?php

namespace ChurchCRM\Service;

use ChurchCRM\Exceptions\PersonDeletionBlockedException;
use ChurchCRM\model\ChurchCRM\EventAttendQuery;
use ChurchCRM\model\ChurchCRM\DonatedItemQuery;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\FinanceAuditQuery;
use ChurchCRM\model\ChurchCRM\LifecycleRecordQuery;
use ChurchCRM\model\ChurchCRM\NoteQuery;
use ChurchCRM\model\ChurchCRM\MultibuyQuery;
use ChurchCRM\model\ChurchCRM\PaddleNumQuery;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\PledgeQuery;
use ChurchCRM\model\ChurchCRM\TimelineEvent;
use ChurchCRM\model\ChurchCRM\TimelineEventQuery;
use ChurchCRM\model\ChurchCRM\VolunteerAssignmentQuery;
use ChurchCRM\model\ChurchCRM\VolunteerResponseQuery;
use ChurchCRM\model\ChurchCRM\VolunteerSwapQuery;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Collection\ObjectCollection;
use Propel\Runtime\Connection\ConnectionInterface;

final class PersonDeletionService
{
    public static function assertCanDelete(Person $person, ?ConnectionInterface $connection = null): void
    {
        $personId = (int) $person->getId();
        $familyId = (int) $person->getFamId();
        $categories = [];

        // Note writes lock the same family and person rows, in this order
        // (Note::preSave), so a note saved while this deletion runs waits for
        // it instead of being read as absent here and then deleted with the
        // person. The family lock also makes two removals from one family see
        // each other before the last-member giving check below. The acting person
        // is locked with the person, before the giving release records them in
        // finance history (FinanceAuditService::lockActor() has the order).
        // The locks come before the first plain read, so the snapshot starts after
        // a write this deletion waited on has committed: MariaDB 11.6.2+ refuses a
        // locking read of a row changed after the snapshot.
        self::lockFamily($familyId, $connection);
        self::lockPeople([$personId, FinanceAuditService::currentActorId()], $connection);

        $blockedReason = $person->getLoginDeletionBlockedReason();
        if ($blockedReason !== null) {
            throw new PersonDeletionBlockedException($blockedReason . ' ' . gettext('Set the person inactive instead of deleting them.'));
        }

        $givingReason = GivingAttributionService::deletionBlockedReason($personId, $connection);
        if ($givingReason !== null) {
            throw new PersonDeletionBlockedException($givingReason);
        }

        if (EventAttendQuery::create()->filterByPersonId($personId)->exists($connection)) {
            $categories[] = gettext('attendance');
        }

        $hasFamilyGiving = $familyId > 0
            && self::countFamilyMembers($familyId, $connection) === 1
            && PledgeQuery::create()->filterByFamId($familyId)->exists($connection);
        // A locking read sees an entry committed by a writer that held this person's row
        // (FinanceAuditService::lockActor) despite an earlier REPEATABLE READ snapshot.
        $editedFinancialRecords = PledgeQuery::create()->filterByEditedBy($personId)->exists($connection)
            || FinanceAuditQuery::create()->filterByActorPerId($personId)->select(['Id'])->lockForShare()->findOne($connection) !== null
            || CanadianDonationReceiptService::hasActed($personId, $connection);
        if ($hasFamilyGiving || $editedFinancialRecords) {
            $categories[] = gettext('financial history');
        }

        if (self::hasSubstantiveNotes(NoteQuery::create()->filterByPerId($personId), $connection)
            || self::hasSubstantiveNotes(NoteQuery::create()->filterByEnteredBy($personId), $connection)
            || self::hasSubstantiveNotes(NoteQuery::create()->filterByEditedBy($personId), $connection)
            || self::hasSubstantiveTimelineEvents(TimelineEventQuery::create()->filterByPerId($personId), $connection)
            || self::hasSubstantiveTimelineEvents(TimelineEventQuery::create()->filterByActorId($personId), $connection)
        ) {
            $categories[] = gettext('notes');
        }

        if (LifecycleRecordQuery::create()->filterByPersonId($personId)->_or()->filterByPartnerPersonId($personId)->exists($connection)) {
            $categories[] = gettext('church register entries');
        }

        if (DonatedItemQuery::create()->filterByDonorId($personId)->_or()->filterByBuyerId($personId)->exists($connection)
            || MultibuyQuery::create()->filterByMbPerId($personId)->exists($connection)
            || PaddleNumQuery::create()->filterByPnPerId($personId)->exists($connection)
        ) {
            $categories[] = gettext('recorded activities');
        }

        // A coordinator may have recorded the append-only response for a
        // volunteer's declined assignment. Deleting the volunteer would
        // cascade that response even though the responder is someone else.
        // Response writers lock the assignment row inside their transaction
        // before appending audit history. Lock those same rows here and keep
        // the locks until the deletion commits, so a response cannot arrive
        // between the history check and the assignment's FK cascade.
        // Locking reads also see committed rows despite an earlier RR snapshot.
        $assignmentIds = VolunteerAssignmentQuery::create()
            ->filterByPersonId($personId)
            ->orderById()
            ->lockForUpdate()
            ->select(['Id'])
            ->find($connection)
            ->toArray();

        if (VolunteerAssignmentQuery::create()->filterByPersonId($personId)
            ->filterByStatus(['accepted', 'substituted', 'completed'], Criteria::IN)->exists($connection)
            || ($assignmentIds !== [] && VolunteerResponseQuery::create()
                ->filterByAssignmentId($assignmentIds, Criteria::IN)
                ->lockForUpdate()->findOne($connection) !== null)
            || VolunteerResponseQuery::create()->filterByPersonId($personId)->exists($connection)
            || VolunteerSwapQuery::create()
                ->filterByProposedByPersonId($personId)
                ->_or()->filterByProposedPersonId($personId)
                ->exists($connection)
        ) {
            $categories[] = gettext('volunteer service history');
        }

        if ($categories !== []) {
            $message = gettext("This person can't be deleted because they have recorded activities. Set the person inactive instead to preserve their history.");
            $message .= ' ' . sprintf(gettext('Recorded history: %s.'), implode(', ', array_unique($categories)));
            throw new PersonDeletionBlockedException($message);
        }
    }

    /**
     * Refuses deleting a family's notes with the family when any of them is a
     * substantive note (not an automatic create or edit entry).
     */
    public static function assertFamilyNotesCanBeDeleted(int $familyId, ?ConnectionInterface $connection = null): void
    {
        if (self::hasSubstantiveNotes(NoteQuery::create()->filterByFamId($familyId), $connection)
            || self::hasSubstantiveTimelineEvents(TimelineEventQuery::create()->filterByFamId($familyId), $connection)
        ) {
            throw new PersonDeletionBlockedException(gettext("This family can't be deleted because it has notes. Set the family inactive instead to preserve its history."));
        }
    }

    /**
     * Family note writers and family deletion use this same row lock before
     * reading protected history, avoiding stale REPEATABLE READ snapshots.
     */
    public static function lockFamily(int $familyId, ?ConnectionInterface $connection = null): void
    {
        if ($familyId <= 0 || $connection === null || !$connection->inTransaction()) {
            return;
        }
        FamilyQuery::create()->filterById($familyId)->lockForUpdate()->select(['Id'])->find($connection);
    }

    /**
     * Locks person rows for the rest of the current transaction, in id order
     * so two writers never wait on each other.
     *
     * @param int[] $personIds
     */
    public static function lockPeople(array $personIds, ?ConnectionInterface $connection = null): void
    {
        $personIds = array_values(array_unique(array_filter(array_map(intval(...), $personIds), fn (int $id): bool => $id > 0)));
        if ($personIds === [] || $connection === null || !$connection->inTransaction()) {
            return;
        }
        sort($personIds);
        PersonQuery::create()
            ->filterById($personIds, Criteria::IN)
            ->orderById()
            ->lockForUpdate()
            ->select(['Id'])
            ->find($connection);
    }

    /**
     * Locks a family's members together with other people in one ascending id order, as
     * lockPeople() does, and returns the members. Pass the member ids read before the transaction
     * began: a read inside it would fix its snapshot before these locks wait.
     *
     * @param int[] $memberIds
     * @param int[] $otherPersonIds
     *
     * @return ObjectCollection<Person>
     *
     * @throws \UnexpectedValueException when the family's members changed since $memberIds was read
     */
    public static function lockFamilyMembers(int $familyId, array $memberIds, array $otherPersonIds, ConnectionInterface $connection): ObjectCollection
    {
        self::lockPeople([...$memberIds, ...$otherPersonIds], $connection);
        $members = PersonQuery::create()->filterByFamId($familyId)->orderById()->lockForUpdate()->find($connection);
        $expected = array_values(array_unique(array_map(intval(...), $memberIds)));
        sort($expected);
        if (array_map(static fn (Person $member): int => (int) $member->getId(), iterator_to_array($members, false)) !== $expected) {
            throw new \UnexpectedValueException(gettext("This family's members just changed. Try again."));
        }

        return $members;
    }

    /**
     * Members of a family, counted with a locking read so the count sees a member removed by
     * another transaction that has committed, whatever this transaction read before.
     */
    public static function countFamilyMembers(int $familyId, ?ConnectionInterface $connection = null): int
    {
        return count(PersonQuery::create()->filterByFamId($familyId)->lockForUpdate()->select(['Id'])->find($connection));
    }

    private static function hasSubstantiveNotes(NoteQuery $query, ?ConnectionInterface $connection): bool
    {
        return $query->exists($connection);
    }

    private static function hasSubstantiveTimelineEvents(TimelineEventQuery $query, ?ConnectionInterface $connection): bool
    {
        // Every timeline event type except the automatic 'create'/'edit' entries is
        // recorded history that blocks hard deletion (#13011).
        return $query->filterByType(TimelineEvent::NON_SUBSTANTIVE_TYPES, Criteria::NOT_IN)->exists($connection);
    }
}
