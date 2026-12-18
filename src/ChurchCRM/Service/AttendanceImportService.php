<?php

namespace ChurchCRM\Service;

use ChurchCRM\model\ChurchCRM\Event;
use ChurchCRM\model\ChurchCRM\EventAttendQuery;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use Propel\Runtime\ActiveQuery\Criteria;

class AttendanceImportService
{
    /**
     * Check the people named by `$ids` in to the event. Each ID is an External Person ID or,
     * failing that, a person ID. Someone already checked in keeps their recorded times.
     *
     * @param string[] $ids
     *
     * @return array{checkedIn: int, alreadyCheckedIn: int, notFound: int, unmatchedIds: string[]}
     */
    public function checkIn(Event $event, array $ids): array
    {
        $personIds = [];
        $unmatchedIds = [];
        foreach (array_unique(array_filter(array_map('trim', $ids), static fn (string $id): bool => $id !== '')) as $id) {
            $personId = $this->findPersonId($id);
            if ($personId === null) {
                $unmatchedIds[] = $id;
            } else {
                $personIds[$personId] = $personId;
            }
        }

        $checkedIn = 0;
        $alreadyCheckedIn = 0;
        foreach ($personIds as $personId) {
            $isCheckedIn = EventAttendQuery::create()
                ->filterByEventId($event->getId())
                ->filterByPersonId($personId)
                ->filterByCheckinDate(null, Criteria::ISNOTNULL)
                ->count() > 0;
            if ($isCheckedIn) {
                $alreadyCheckedIn++;
                continue;
            }
            $event->checkInPerson($personId);
            $checkedIn++;
        }

        return [
            'checkedIn'        => $checkedIn,
            'alreadyCheckedIn' => $alreadyCheckedIn,
            'notFound'         => count($unmatchedIds),
            'unmatchedIds'     => $unmatchedIds,
        ];
    }

    /**
     * An External Person ID held by several people names nobody: guessing would record the wrong person.
     */
    private function findPersonId(string $id): ?int
    {
        $matches = PersonQuery::create()
            ->filterByLiving()
            ->filterByExternalId($id, Criteria::EQUAL)
            ->limit(2)
            ->find();
        if ($matches->count() > 0) {
            return $matches->count() === 1 ? (int) $matches->getFirst()->getId() : null;
        }

        if (!ctype_digit($id)) {
            return null;
        }
        $person = PersonQuery::create()->filterByLiving()->filterById((int) $id)->findOne();

        return $person === null ? null : (int) $person->getId();
    }
}
