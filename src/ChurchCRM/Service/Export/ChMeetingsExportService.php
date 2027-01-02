<?php

namespace ChurchCRM\Service\Export;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\model\ChurchCRM\PersonQuery;

final class ChMeetingsExportService
{
    public function artifact(): ExportArtifact
    {
        $headers = [
            'First Name',
            'Last Name',
            'Middle Name',
            'Gender',
            'Marital Status',
            'Anniversary',
            'Engagement Date',
            'Birthdate',
            'Mobile Phone',
            'Home Phone',
            'Email',
            'Facebook',
            'School',
            'Grade',
            'Employer',
            'Job Title',
            'Talents And Hobbies',
            'Address Line',
            'Address Line 2',
            'City',
            'State',
            'Zip Code',
            'Notes',
            'Join Date',
            'Family Id',
            'Family Role',
            'Baptism Date',
            'Baptism Location',
            'Nickname',
        ];
        $people = PersonQuery::create()->leftJoinWithFamily()->find();
        $rows = [];
        foreach ($people as $person) {
            $family = $person->getFamily();
            $familyRole = $person->getFamilyRoleName();
            if ($familyRole === 'Head of Household') {
                $familyRole = 'Primary';
            }
            $rows[] = [
                $person->getFirstName(),
                $person->getLastName(),
                $person->getMiddleName(),
                $person->getGenderName(),
                '',
                $family ? $family->getWeddingdate(SystemConfig::getValue('sDateFormatLong')) : '',
                '',
                $person->getFormattedBirthDate(false),
                $person->getCellPhone(),
                $person->getHomePhone(),
                $person->getEmail(),
                $person->getFacebook(),
                '',
                $person->getGradeName() ?? '',
                '',
                '',
                '',
                $person->getAddress1(),
                $person->getAddress2(),
                $person->getCity(),
                $person->getState(),
                $person->getZip(),
                '',
                $person->getMembershipDate(SystemConfig::getValue('sDateFormatLong')),
                $family ? $family->getId() : '',
                $familyRole,
                '',
                '',
                '',
            ];
        }

        return ExportFiles::csv($headers, $rows, 'ChMeetings-' . date(SystemConfig::getValue('sDateFilenameFormat')) . '.csv');
    }
}
