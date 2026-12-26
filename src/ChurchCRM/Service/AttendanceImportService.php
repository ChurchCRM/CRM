<?php

namespace ChurchCRM\Service;

use ChurchCRM\model\ChurchCRM\Event;
use ChurchCRM\model\ChurchCRM\EventAttend;
use ChurchCRM\model\ChurchCRM\EventAttendQuery;
use ChurchCRM\model\ChurchCRM\Map\EventAttendTableMap;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\Plugin\Hook\HookManager;
use ChurchCRM\Plugin\Hooks;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Exception\PropelException;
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
        foreach (array_unique(array_filter(array_map(trim(...), $ids), static fn (string $id): bool => $id !== '')) as $id) {
            $personId = $this->findPersonId($id, $idNamespace);
            if ($personId === null) {
                $unmatchedIds[] = $id;
            } else {
                $personIds[$personId] = $personId;
            }
        }

        $checkedIn = 0;
        $alreadyCheckedIn = 0;
        // Each person's write stands alone: it never rewrites a stored check-in, so an import
        // that stops part way can simply run again.
        $con = Propel::getWriteConnection(EventAttendTableMap::DATABASE_NAME);
        foreach ($personIds as $personId) {
            if ($this->checkInIfAbsent($event, $personId, $con)) {
                $checkedIn++;
            } else {
                $alreadyCheckedIn++;
            }
        }

        return [
            'checkedIn'        => $checkedIn,
            'alreadyCheckedIn' => $alreadyCheckedIn,
            'notFound'         => count($unmatchedIds),
            'unmatchedIds'     => $unmatchedIds,
        ];
    }

    /**
     * Record a check-in only when none is stored. A row left by a bare checkout is filled by one
     * conditional UPDATE; otherwise a new row is inserted, and the (event_id, person_id) unique key
     * turns a check-in that lands in between into a duplicate, counted as already checked in.
     * Unlike Event::checkInPerson(), which the check-in API uses to refresh the time, this never
     * overwrites a stored check-in. The check-in hook fires only for a row this import inserted.
     *
     * @return bool true when this call recorded the check-in, false when one was already stored
     */
    private function checkInIfAbsent(Event $event, int $personId, ConnectionInterface $con): bool
    {
        $now = date('Y-m-d H:i:s');
        $attendance = static fn (): EventAttendQuery => EventAttendQuery::create()
            ->filterByEventId($event->getId())
            ->filterByPersonId($personId);

        $filled = $attendance()
            ->filterByCheckinDate(null, Criteria::ISNULL)
            ->update(['CheckinDate' => $now, 'CheckinId' => null, 'CheckoutDate' => null, 'CheckoutId' => null], $con);
        if ($filled > 0) {
            return true;
        }
        if ($attendance()->count($con) > 0) {
            return false;
        }
        try {
            (new EventAttend())
                ->setEventId($event->getId())
                ->setPersonId($personId)
                ->setCheckinDate($now)
                ->save($con);
        } catch (PropelException $e) {
            if (self::isDuplicateKey($e)) {
                return false;
            }

            throw $e;
        }

        HookManager::doAction(Hooks::EVENT_CHECKIN, $attendance()->findOne($con), $event, $personId);

        return true;
    }

    private static function isDuplicateKey(\Throwable $e): bool
    {
        for (; $e !== null; $e = $e->getPrevious()) {
            if ($e instanceof \PDOException && (int) ($e->errorInfo[1] ?? 0) === 1062) {
                return true;
            }
        }

        return false;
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
