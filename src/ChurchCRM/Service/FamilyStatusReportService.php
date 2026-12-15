<?php

namespace ChurchCRM\Service;

use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use Propel\Runtime\ActiveQuery\Criteria;

/** Read-only lists of families and people whose active status disagrees. */
class FamilyStatusReportService
{
    /**
     * Active families whose people are all deceased or deactivated. A family with no people is not listed.
     *
     * @return Family[]
     */
    public function getActiveFamiliesWithoutActivePeople(): array
    {
        $withPeople = PersonQuery::create()->select(['FamId'])->distinct()->find()->toArray();
        $withActivePeople = PersonQuery::create()
            ->filterByDateDeactivated(null, Criteria::ISNULL)
            ->filterByLiving()
            ->select(['FamId'])
            ->distinct()
            ->find()
            ->toArray();

        return iterator_to_array(FamilyQuery::create()
            ->filterByActive()
            ->filterById(array_values(array_diff($withPeople, $withActivePeople)), Criteria::IN)
            ->orderByName()
            ->find(), false);
    }

    /**
     * Living, not deactivated people whose family is deactivated.
     *
     * @return Person[]
     */
    public function getActivePeopleInInactiveFamilies(): array
    {
        return iterator_to_array(PersonQuery::create()
            ->filterByDateDeactivated(null, Criteria::ISNULL)
            ->filterByLiving()
            ->joinWithFamily()
            ->where('Family.DateDeactivated IS NOT NULL')
            ->orderByLastName()
            ->orderByFirstName()
            ->find(), false);
    }
}
