<?php

namespace ChurchCRM\Service;

use ChurchCRM\model\ChurchCRM\GroupQuery;
use ChurchCRM\model\ChurchCRM\ListOptionQuery;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\Person2group2roleP2g2rQuery;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\UserQuery;
use Propel\Runtime\ActiveQuery\Criteria;

class SundaySchoolService
{
    public const string TEACHER_NOT_USER = 'not-user';
    public const string TEACHER_NO_EMAIL = 'no-email';
    public const string TEACHER_INVITED = 'invited';

    /**
     * Sign-in gap of each person, keyed by person id. A person who has a working
     * account is left out.
     *
     * @param list<int> $personIds
     * @return array<int, array{status: string, name: string, email: string}>
     */
    public function getSignInGaps(array $personIds): array
    {
        if ($personIds === []) {
            return [];
        }

        $accounts = [];
        foreach (UserQuery::create()->filterByPersonId($personIds, Criteria::IN)->find() as $user) {
            $accounts[(int) $user->getPersonId()] = (bool) $user->getNeedPasswordChange();
        }

        $gaps = [];
        foreach (PersonQuery::create()->filterById($personIds, Criteria::IN)->find() as $person) {
            if ($person->isDeceased()) {
                continue;
            }
            $id = (int) $person->getId();
            $email = trim((string) $person->getEmail());
            if (isset($accounts[$id])) {
                if (!$accounts[$id]) {
                    continue;
                }
                $status = self::TEACHER_INVITED;
            } else {
                $status = $email === '' ? self::TEACHER_NO_EMAIL : self::TEACHER_NOT_USER;
            }
            $gaps[$id] = ['status' => $status, 'name' => $person->getFullName(), 'email' => $email];
        }

        return $gaps;
    }

    /**
     * Sign-in gap of a person who holds the Teacher role in the given Sunday School class,
     * or null when they are not such a teacher or have a working account.
     *
     * @return array{status: string, name: string, email: string}|null
     */
    public function getTeacherSignInGap(int $groupId, int $personId): ?array
    {
        foreach ($this->getClassByRole((string) $groupId, 'Teacher') as $teacher) {
            if ((int) $teacher->getId() === $personId) {
                return $this->getSignInGaps([$personId])[$personId] ?? null;
            }
        }

        return null;
    }

    /**
     * Every teacher of every Sunday School class who cannot sign in yet, one row per person.
     *
     * @return list<array{personId: int, name: string, email: string, status: string, classes: list<array{id: int, name: string}>}>
     */
    public function getTeachersToInvite(): array
    {
        $groups = GroupQuery::create()->filterByType(4)->orderByName(Criteria::ASC)->find();
        $listIds = [];
        foreach ($groups as $group) {
            if ($group->getRoleListId() !== null) {
                $listIds[] = $group->getRoleListId();
            }
        }
        if ($listIds === []) {
            return [];
        }

        $teacherOption = [];
        foreach (ListOptionQuery::create()->filterById(array_unique($listIds), Criteria::IN)->filterByOptionName('Teacher')->find() as $option) {
            $teacherOption[$option->getId()] = $option->getOptionId();
        }

        $classesByPerson = [];
        foreach ($groups as $group) {
            $roleId = $teacherOption[$group->getRoleListId()] ?? null;
            if ($roleId === null) {
                continue;
            }
            foreach (Person2group2roleP2g2rQuery::create()->filterByGroupId($group->getId())->filterByRoleId($roleId)->find() as $membership) {
                $classesByPerson[(int) $membership->getPersonId()][] = ['id' => (int) $group->getId(), 'name' => (string) $group->getName()];
            }
        }

        $rows = [];
        foreach ($this->getSignInGaps(array_keys($classesByPerson)) as $personId => $gap) {
            $rows[] = ['personId' => $personId, ...$gap, 'classes' => $classesByPerson[$personId]];
        }
        usort($rows, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return $rows;
    }

    /**
     * Get statistics for all Sunday School classes (type 4), including classes
     * with zero members.
     *
     * @return array<int, array{id: int, name: string, teachers: int, kids: int}>
     */
    public function getClassStats(): array
    {
        // First, get all Sunday School groups (type 4). This guarantees we
        // include classes with zero members.
        $groups = GroupQuery::create()
            ->filterByType(4)
            ->orderByName(Criteria::ASC)
            ->find();

        // Collect all role list IDs, then batch-fetch their role options in one query
        $roleListIds = [];
        foreach ($groups as $group) {
            if ($group->getRoleListId() !== null) {
                $roleListIds[] = $group->getRoleListId();
            }
        }
        $roleListIds = array_unique($roleListIds);

        // Build a lookup: [listId][optionId] => roleName
        $roleNameLookup = [];
        if ($roleListIds !== []) {
            $allRoleOptions = ListOptionQuery::create()
                ->filterById($roleListIds, Criteria::IN)
                ->find();
            foreach ($allRoleOptions as $option) {
                $roleNameLookup[$option->getId()][$option->getOptionId()] = $option->getOptionName();
            }
        }

        // Batch-fetch all role assignments for all SS groups in one query
        $groupIds = [];
        foreach ($groups as $group) {
            $groupIds[] = $group->getId();
        }

        // [groupId] => ['teachers' => int, 'kids' => int]
        $groupCounts = [];
        if ($groupIds !== []) {
            $allAssignments = Person2group2roleP2g2rQuery::create()
                ->filterByGroupId($groupIds, Criteria::IN)
                ->find();

            foreach ($allAssignments as $assignment) {
                $gid = $assignment->getGroupId();
                $roleId = $assignment->getRoleId();

                // Find the role list for this group
                $group = null;
                foreach ($groups as $g) {
                    if ($g->getId() === $gid) {
                        $group = $g;
                        break;
                    }
                }
                if ($group === null || $group->getRoleListId() === null) {
                    continue;
                }

                $listId = $group->getRoleListId();
                $roleName = $roleNameLookup[$listId][$roleId] ?? null;

                if ($roleName === 'Teacher') {
                    $groupCounts[$gid]['teachers'] = ($groupCounts[$gid]['teachers'] ?? 0) + 1;
                } elseif ($roleName === 'Student') {
                    $groupCounts[$gid]['kids'] = ($groupCounts[$gid]['kids'] ?? 0) + 1;
                }
            }
        }

        $classInfo = [];
        foreach ($groups as $group) {
            $gid = $group->getId();
            $classInfo[] = [
                'id'       => $gid,
                'name'     => $group->getName(),
                'teachers' => $groupCounts[$gid]['teachers'] ?? 0,
                'kids'     => $groupCounts[$gid]['kids'] ?? 0,
            ];
        }

        return $classInfo;
    }

    /**
     * Get aggregate gender/family stats across all Sunday School classes in a
     * single batch — avoids the N+1 pattern of calling getKidsFullDetails()
     * per class.
     *
     * @return array{maleKids: int, femaleKids: int, familyCount: int}
     */
    public function getDashboardStudentStats(): array
    {
        $groups = GroupQuery::create()
            ->filterByType(4)
            ->find();

        // Resolve all "Student" role option IDs across SS groups
        $roleListIds = [];
        foreach ($groups as $group) {
            if ($group->getRoleListId() !== null) {
                $roleListIds[] = $group->getRoleListId();
            }
        }
        $roleListIds = array_unique($roleListIds);

        $studentOptionIds = [];
        $roleListToStudentOption = [];
        if ($roleListIds !== []) {
            $options = ListOptionQuery::create()
                ->filterById($roleListIds, Criteria::IN)
                ->filterByOptionName('Student')
                ->find();
            foreach ($options as $opt) {
                $studentOptionIds[] = $opt->getOptionId();
                $roleListToStudentOption[$opt->getId()] = $opt->getOptionId();
            }
        }

        if ($studentOptionIds === []) {
            return ['maleKids' => 0, 'femaleKids' => 0, 'familyCount' => 0];
        }

        // Build group-to-studentRoleId map
        $groupStudentRole = [];
        foreach ($groups as $group) {
            $listId = $group->getRoleListId();
            if ($listId !== null && isset($roleListToStudentOption[$listId])) {
                $groupStudentRole[$group->getId()] = $roleListToStudentOption[$listId];
            }
        }

        // Single query: all student memberships across all SS groups, joined with Person
        $groupIds = array_keys($groupStudentRole);
        if ($groupIds === []) {
            return ['maleKids' => 0, 'femaleKids' => 0, 'familyCount' => 0];
        }

        $memberships = Person2group2roleP2g2rQuery::create()
            ->joinWithPerson()
            ->filterByGroupId($groupIds, Criteria::IN)
            ->filterByRoleId(array_unique(array_values($groupStudentRole)), Criteria::IN)
            ->find();

        $maleKids = 0;
        $femaleKids = 0;
        $familyIds = [];
        $seenPersonIds = [];

        foreach ($memberships as $membership) {
            // Verify role matches expected student role for this group
            $gid = $membership->getGroupId();
            if (!isset($groupStudentRole[$gid]) || $membership->getRoleId() !== $groupStudentRole[$gid]) {
                continue;
            }

            $person = $membership->getPerson();
            $pid = $person->getId();

            // Skip deceased students
            if ($person->isDeceased()) {
                continue;
            }

            // Deduplicate students enrolled in multiple classes
            if (isset($seenPersonIds[$pid])) {
                continue;
            }
            $seenPersonIds[$pid] = true;

            if ($person->getGender() === 1) {
                $maleKids++;
            } elseif ($person->getGender() === 2) {
                $femaleKids++;
            }

            if ($person->getFamId() !== null) {
                $familyIds[] = $person->getFamId();
            }
        }

        return [
            'maleKids'    => $maleKids,
            'femaleKids'  => $femaleKids,
            'familyCount' => count(array_unique($familyIds)),
        ];
    }

    /**
     * @return Person[]
     */
    public function getClassByRole(string $groupId, string $role): array
    {
        $group = GroupQuery::create()
            ->filterByType(4)
            ->findPk((int) $groupId);

        if ($group === null) {
            return [];
        }

        $roleOption = ListOptionQuery::create()
            ->filterById($group->getRoleListId())
            ->filterByOptionName($role)
            ->findOne();

        if ($roleOption === null) {
            return [];
        }

        $memberships = Person2group2roleP2g2rQuery::create()
            ->joinWithPerson()
            ->filterByRoleId($roleOption->getOptionId())
            ->findByGroupId((int) $groupId);

        $members = [];
        foreach ($memberships as $membership) {
            $person = $membership->getPerson();
            if ($person !== null && !$person->isDeceased()) {
                $members[] = $person;
            }
        }

        return $members;
    }

    public function getKidsGender(string $groupId): array
    {
        $kids = $this->getClassByRole($groupId, 'Student');
        $boys = 0;
        $girls = 0;
        $unknown = 0;

        foreach ($kids as $kid) {
            switch ($kid->getGender()) {
                case 1:
                    $boys++;
                    break;
                case 2:
                    $girls++;
                    break;
                default:
                    $unknown++;
            }
        }

        return ['Male' => $boys, 'Female' => $girls, 'Other' => $unknown];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getKidsFullDetails(string $groupId): array
    {
        $group = GroupQuery::create()
            ->filterByType(4)
            ->findPk((int) $groupId);

        if ($group === null) {
            return [];
        }

        $roleOption = ListOptionQuery::create()
            ->filterById($group->getRoleListId())
            ->filterByOptionName('Student')
            ->findOne();

        if ($roleOption === null) {
            return [];
        }

        $memberships = Person2group2roleP2g2rQuery::create()
            ->joinWithPerson()
            ->filterByRoleId($roleOption->getOptionId())
            ->addAscendingOrderByColumn('per_LastName')
            ->addAscendingOrderByColumn('per_FirstName')
            ->findByGroupId((int) $groupId);

        $kids = [];
        foreach ($memberships as $membership) {
            $kid = $membership->getPerson();
            $fam = $kid->getFamily();

            $dad = null;
            $mom = null;
            if ($fam !== null) {
                foreach ($fam->getAdults() as $adult) {
                    if ($adult->getGender() === 1 && $dad === null) {
                        $dad = $adult;
                    } elseif ($adult->getGender() === 2 && $mom === null) {
                        $mom = $adult;
                    }
                }
            }

            $kids[] = [
                'kidId'       => $kid->getId(),
                'kidGender'   => $kid->getGender(),
                'firstName'   => $kid->getFirstName(),
                'kidEmail'    => $kid->getEmail(),
                'LastName'    => $kid->getLastName(),
                'grade'       => $kid->getGradeName(),
                'birthDay'    => $kid->getBirthDay(),
                'birthMonth'  => $kid->getBirthMonth(),
                'birthYear'   => $kid->getBirthYear(),
                'deceased'    => $kid->isDeceased(),
                'birthdayIn'  => $kid->isDeceased() ? null : $kid->daysUntilBirthday(7),
                'mobilePhone' => $kid->getCellPhone(),
                'hideAge'     => $kid->hideAge(),
                'homePhone'   => $fam?->getHomePhone(),
                'fam_id'      => $fam?->getId(),
                'dadId'       => $dad?->getId(),
                'dadFirstName'=> $dad?->getFirstName(),
                'dadLastName' => $dad?->getLastName(),
                'dadCellPhone'=> $dad?->getCellPhone(),
                'dadEmail'    => $dad?->getEmail(),
                'momId'       => $mom?->getId(),
                'momFirstName'=> $mom?->getFirstName(),
                'momLastName' => $mom?->getLastName(),
                'momCellPhone'=> $mom?->getCellPhone(),
                'momEmail'    => $mom?->getEmail(),
                'Address1'    => $fam?->getAddress1(),
                'Address2'    => $fam?->getAddress2(),
                'city'        => $fam?->getCity(),
                'state'       => $fam?->getState(),
                'zip'         => $fam?->getZip(),
            ];
        }

        return $kids;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getKidsWithoutClasses(): array
    {
        // Dynamically resolve all "Student" role option IDs from the role lists
        // assigned to Sunday School groups (type 4).  Each group may define its
        // own role list, so we collect every distinct list ID first, then look up
        // the "Student" option within those lists.
        $sundaySchoolGroups = GroupQuery::create()
            ->filterByType(4)
            ->find();

        $roleListIds = [];
        foreach ($sundaySchoolGroups as $ssGroup) {
            if ($ssGroup->getRoleListId() !== null) {
                $roleListIds[] = $ssGroup->getRoleListId();
            }
        }
        $roleListIds = array_unique($roleListIds);

        $studentRoleIds = [2]; // fallback: used when no Sunday School groups exist or none have a 'Student' role option
        if ($roleListIds !== []) {
            $resolved = ListOptionQuery::create()
                ->filterById($roleListIds, Criteria::IN)
                ->filterByOptionName('Student')
                ->select(['OptionId'])
                ->find()
                ->toArray();
            if (!empty($resolved)) {
                $studentRoleIds = array_unique($resolved);
            }
        }

        // Get all person IDs already enrolled as students in any Sunday School group
        $enrolledPersonIds = Person2group2roleP2g2rQuery::create()
            ->useGroupQuery()
                ->filterByType(4)
            ->endUse()
            ->filterByRoleId($studentRoleIds, Criteria::IN)
            ->select(['PersonId'])
            ->find()
            ->toArray();

        // Find children (family role = Child) with active classification in non-deactivated families
        // who are not enrolled in any Sunday School class
        $kidsQuery = PersonQuery::create()
            ->filterByClsId([1, 2], Criteria::IN)
            ->filterByFmrId(3)
            ->useFamilyQuery(null, Criteria::INNER_JOIN)
                ->filterByDateDeactivated(null, Criteria::ISNULL)
            ->endUse();

        if (!empty($enrolledPersonIds)) {
            $kidsQuery->filterById($enrolledPersonIds, Criteria::NOT_IN);
        }

        $kids = [];
        foreach ($kidsQuery->find() as $kid) {
            $fam = $kid->getFamily();
            $kids[] = [
                'kidId'       => $kid->getId(),
                'famId'       => $kid->getFamId(),
                'firstName'   => $kid->getFirstName(),
                'LastName'    => $kid->getLastName(),
                'birthDay'    => $kid->getBirthDay(),
                'birthMonth'  => $kid->getBirthMonth(),
                'birthYear'   => $kid->getBirthYear(),
                'mobilePhone' => $kid->getCellPhone(),
                'hideAge'     => $kid->hideAge(),
                'Address1'    => $fam?->getAddress1(),
                'Address2'    => $fam?->getAddress2(),
                'city'        => $fam?->getCity(),
                'state'       => $fam?->getState(),
                'zip'         => $fam?->getZip(),
            ];
        }

        return $kids;
    }
}
