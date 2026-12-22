<?php

namespace ChurchCRM\Service;

use ChurchCRM\model\ChurchCRM\Event;
use ChurchCRM\model\ChurchCRM\EventAttendQuery;
use ChurchCRM\model\ChurchCRM\Map\EventAttendTableMap;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\Plugin\Hook\HookManager;
use ChurchCRM\Plugin\Hooks;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;

class AttendanceImportService
{
    /** The CSV header names an External Person ID column: values are External Person IDs only. */
    public const ID_NAMESPACE_EXTERNAL = 'external';

    /** The CSV header names a person ID column: values are person IDs only. */
    public const ID_NAMESPACE_PERSON = 'person';

    /** The CSV header is a generic ID column: an External Person ID, or a person ID failing that. */
    public const ID_NAMESPACE_GENERIC = 'generic';

    /**
     * Check the people named by `$ids` in to the event. Someone already checked in keeps
     * their recorded times.
     *
     * @param string[] $ids
     *
     * @return array{checkedIn: int, alreadyCheckedIn: int, notFound: int, unmatchedIds: string[]}
     */
    public function checkIn(Event $event, array $ids, string $idNamespace = self::ID_NAMESPACE_GENERIC): array
    {
        $personIds = [];
        $unmatchedIds = [];
        foreach (array_unique(array_filter(array_map('trim', $ids), static fn (string $id): bool => $id !== '')) as $id) {
            $personId = $this->findPersonId($id, $idNamespace);
            if ($personId === null) {
                $unmatchedIds[] = $id;
            } else {
                $personIds[$personId] = $personId;
            }
        }

        $checkedIn = 0;
        $alreadyCheckedIn = 0;
        // One transaction for the whole import. Each person is written by a single atomic
        // statement, so a check-in committed by someone else at any moment is never rewritten.
        $con = Propel::getWriteConnection(EventAttendTableMap::DATABASE_NAME);
        $con->beginTransaction();
        try {
            foreach ($personIds as $personId) {
                if ($this->checkInIfAbsent($event, $personId, $con)) {
                    $checkedIn++;
                } else {
                    $alreadyCheckedIn++;
                }
            }
            $con->commit();
        } catch (\Throwable $e) {
            $con->rollBack();
            throw $e;
        }

        return [
            'checkedIn'        => $checkedIn,
            'alreadyCheckedIn' => $alreadyCheckedIn,
            'notFound'         => count($unmatchedIds),
            'unmatchedIds'     => $unmatchedIds,
        ];
    }

    /**
     * Record a check-in only when none is stored, in one statement: the (event_id, person_id)
     * unique key makes a concurrent insert land as a duplicate, and the duplicate branch fills
     * only a row with no check-in time (a row left by a bare checkout). A stored check-in keeps
     * its time, checkout and checked-in-by. Unlike Event::checkInPerson(), which the check-in
     * API uses to refresh the time, this never overwrites.
     *
     * MySQL and MariaDB report 1 affected row for an insert, 2 for a changed duplicate and 0
     * when nothing changed (the connection does not set CLIENT_FOUND_ROWS). The assignments run
     * left to right, so checkin_date comes last: the earlier ones still see it as NULL.
     *
     * @return bool true when this call recorded the check-in, false when one was already stored
     */
    private function checkInIfAbsent(Event $event, int $personId, ConnectionInterface $con): bool
    {
        $now = date('Y-m-d H:i:s');
        $statement = $con->prepare(
            'INSERT INTO ' . EventAttendTableMap::TABLE_NAME
            . ' (event_id, person_id, checkin_date, checkin_id, checkout_date, checkout_id) VALUES (?, ?, ?, NULL, NULL, NULL)'
            . ' ON DUPLICATE KEY UPDATE'
            . ' checkin_id = IF(checkin_date IS NULL, NULL, checkin_id),'
            . ' checkout_date = IF(checkin_date IS NULL, NULL, checkout_date),'
            . ' checkout_id = IF(checkin_date IS NULL, NULL, checkout_id),'
            . ' checkin_date = IF(checkin_date IS NULL, VALUES(checkin_date), checkin_date)'
        );
        $statement->execute([$event->getId(), $personId, $now]);
        if ($statement->rowCount() === 0) {
            return false;
        }

        $record = EventAttendQuery::create()
            ->filterByEventId($event->getId())
            ->filterByPersonId($personId)
            ->findOne($con);
        HookManager::doAction(Hooks::EVENT_CHECKIN, $record, $event, $personId);

        return true;
    }

    private function findPersonId(string $id, string $idNamespace): ?int
    {
        if ($idNamespace !== self::ID_NAMESPACE_PERSON) {
            $matches = $this->personIdsByExternalId($id);
            if (count($matches) === 1) {
                return $matches[0];
            }
            if (count($matches) > 1) {
                // An External Person ID held by several people names nobody: guessing
                // would record the wrong person.
                return null;
            }
            if ($idNamespace === self::ID_NAMESPACE_EXTERNAL) {
                return null;
            }
        }

        if (!ctype_digit($id)) {
            return null;
        }
        $person = PersonQuery::create()->filterByLiving()->filterById((int) $id)->findOne();

        return $person === null ? null : (int) $person->getId();
    }

    /**
     * Person IDs whose External Person ID is exactly `$id`. The database comparison runs
     * under a case- and accent-insensitive collation, so AB12 would also return the person
     * holding ab12; the exact string comparison here is the match that counts, the same
     * rule ImportPersonMatcher applies.
     *
     * @return int[]
     */
    private function personIdsByExternalId(string $id): array
    {
        $personIds = [];
        $candidates = PersonQuery::create()
            ->filterByLiving()
            ->filterByExternalId($id, Criteria::EQUAL)
            ->find();
        foreach ($candidates as $person) {
            if ((string) $person->getExternalId() === $id) {
                $personIds[] = (int) $person->getId();
            }
        }

        return $personIds;
    }
}
