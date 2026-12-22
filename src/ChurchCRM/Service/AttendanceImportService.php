<?php

namespace ChurchCRM\Service;

use ChurchCRM\model\ChurchCRM\Event;
use ChurchCRM\model\ChurchCRM\EventAttendQuery;
use ChurchCRM\model\ChurchCRM\Map\EventAttendTableMap;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use Propel\Runtime\ActiveQuery\Criteria;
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
        // One transaction for the whole import, so the already-checked-in test and the
        // check-in itself cannot interleave with a second import running at the same time.
        $con = Propel::getWriteConnection(EventAttendTableMap::DATABASE_NAME);
        $con->beginTransaction();
        try {
            foreach ($personIds as $personId) {
                $isCheckedIn = EventAttendQuery::create()
                    ->filterByEventId($event->getId())
                    ->filterByPersonId($personId)
                    ->filterByCheckinDate(null, Criteria::ISNOTNULL)
                    ->count($con) > 0;
                if ($isCheckedIn) {
                    $alreadyCheckedIn++;
                    continue;
                }
                $event->checkInPerson($personId, null, $con);
                $checkedIn++;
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
