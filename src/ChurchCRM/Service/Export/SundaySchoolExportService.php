<?php

namespace ChurchCRM\Service\Export;

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\model\ChurchCRM\GroupQuery;
use ChurchCRM\model\ChurchCRM\ListOptionQuery;
use ChurchCRM\model\ChurchCRM\Map\PersonTableMap;
use ChurchCRM\model\ChurchCRM\Person2group2roleP2g2rQuery;
use ChurchCRM\Service\PersonService;
use ChurchCRM\Service\SundaySchoolService;
use Propel\Runtime\ActiveQuery\Criteria;

final class SundaySchoolExportService
{
    public function emailCsv(): ExportArtifact
    {
        $personService = new PersonService();
        $sundaySchoolService = new SundaySchoolService();
        $groups = GroupQuery::create()->filterByActive(true)->filterByIncludeInEmailExport(true)->find();

        $headers = ['CRM ID', 'FirstName', 'LastName', 'Email'];
        foreach ($groups as $group) {
            $headers[] = $group->getName();
        }

        $sundaySchoolsParents = [];
        foreach ($groups as $group) {
            if (!$group->isSundaySchool()) {
                continue;
            }
            $parentIds = [];
            foreach ($sundaySchoolService->getKidsFullDetails($group->getId()) as $kid) {
                if ($kid['dadId'] !== null) {
                    $parentIds[] = (int) $kid['dadId'];
                }
                if ($kid['momId'] !== null) {
                    $parentIds[] = (int) $kid['momId'];
                }
            }
            $sundaySchoolsParents[$group->getId()] = $parentIds;
        }

        $rows = [];
        foreach ($personService->getPeopleEmailsAndGroups() as $person) {
            $row = [$person['id'], $person['firstName'], $person['lastName'], $person['email']];
            foreach ($groups as $group) {
                $groupRole = $person[$group->getName()] ?? '';
                if ($groupRole === '' && $group->isSundaySchool() && in_array((int) $person['id'], $sundaySchoolsParents[$group->getId()], true)) {
                    $groupRole = 'Parent';
                }
                $row[] = $groupRole;
            }
            $rows[] = $row;
        }

        return ExportFiles::csv($headers, $rows, 'EmailExport-' . date(SystemConfig::getValue('sDateFilenameFormat')) . '.csv');
    }

    public function classListCsv(): ExportArtifact
    {
        $headers = [
            'Class', 'Role', 'First Name', 'Last Name', 'Birth Date',
            'Mobile', 'Home Phone', 'Home Address',
            'Dad Name', 'Dad Mobile', 'Dad Email',
            'Mom Name', 'Mom Mobile', 'Mom Email',
            'Properties',
        ];
        $rows = [];
        $viewer = AuthenticationManager::getCurrentUser();
        $groups = GroupQuery::create()->orderByName(Criteria::ASC)->filterByType(4)->find();

        foreach ($groups as $group) {
            $memberships = Person2group2roleP2g2rQuery::create()
                ->joinWithPerson()
                ->orderBy(PersonTableMap::COL_PER_LASTNAME)
                ->_and()->orderBy(PersonTableMap::COL_PER_FIRSTNAME)
                ->findByGroupId($group->getId());

            foreach ($memberships as $membership) {
                $groupRole = ListOptionQuery::create()
                    ->filterById($group->getRoleListId())
                    ->filterByOptionId($membership->getRoleId())
                    ->findOne();
                $roleName = $groupRole ? $groupRole->getOptionName() : '';
                $member = $membership->getPerson();
                $family = $member->getFamily();
                $address = '';
                $dadName = '';
                $dadCell = '';
                $dadEmail = '';
                $momName = '';
                $momCell = '';
                $momEmail = '';

                if ($family !== null) {
                    $address = $family->getAddress();
                    if ($roleName === 'Student') {
                        foreach ($family->getAdults() as $adult) {
                            if ($adult->getGender() === 1) {
                                $dadName = $adult->getFirstName() . ' ' . $adult->getLastName();
                                $dadCell = $adult->getCellPhone();
                                $dadEmail = $adult->getEmail();
                            } elseif ($adult->getGender() === 2) {
                                $momName = $adult->getFirstName() . ' ' . $adult->getLastName();
                                $momCell = $adult->getCellPhone();
                                $momEmail = $adult->getEmail();
                            }
                        }
                    }
                }

                $props = '';
                if ($roleName === 'Student') {
                    $propNames = [];
                    foreach ($member->getProperties() as $property) {
                        $propNames[] = gettext($property->getProperty()->getProName());
                    }
                    $props = implode(', ', $propNames);
                }

                $birthDate = '';
                $birthYear = $member->getVisibleBirthYear($viewer);
                $birthMonth = $member->getBirthMonth();
                $birthDay = $member->getBirthDay();
                if (!empty($birthYear)) {
                    $date = \DateTime::createFromFormat('Y-m-d', $birthYear . '-' . $birthMonth . '-' . $birthDay);
                    if ($date !== false) {
                        $birthDate = $date->format(SystemConfig::getValue('sDateFormatLong'));
                    }
                }

                $rows[] = [
                    $group->getName(),
                    $roleName,
                    $member->getFirstName(),
                    $member->getLastName(),
                    $birthDate,
                    $member->getCellPhone(),
                    $member->getHomePhone(),
                    $address,
                    $dadName,
                    $dadCell,
                    $dadEmail,
                    $momName,
                    $momCell,
                    $momEmail,
                    $props,
                ];
            }
        }

        return ExportFiles::csv($headers, $rows, 'SundaySchool-' . date(SystemConfig::getValue('sDateFilenameFormat')) . '.csv');
    }
}
