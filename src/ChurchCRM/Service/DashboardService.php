<?php

namespace ChurchCRM\Service;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\model\ChurchCRM\EventAttendQuery;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\GroupQuery;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use Propel\Runtime\ActiveQuery\Criteria;

const GENDER_STATS_UNASSIGNED = 0;
const GENDER_STATS_MAN = 1;
const GENDER_STATS_WOMAN = 2;
const GENDER_STATS_BOY = 3;
const GENDER_STATS_GIRL = 4;

class DashboardService
{
    public function getFamilyCount(): array
    {
        $familyCount = FamilyQuery::create()
            ->filterByDateDeactivated()
            ->filterByNeedsReview(false)
            ->count();

        return ['familyCount' => $familyCount];
    }

    /**
     * @return array{families: int, People: int, SundaySchool: int, Groups: int, events: int}
     */
    public function getOverviewCounts(): array
    {
        return [
            'families' => $this->getFamilyCount()['familyCount'],
            'People' => PersonQuery::create()->filterByActive()
                ->leftJoinWithFamily()
                ->where('Family.DateDeactivated is null')
                ->filterByLiving()
                ->count(),
            'SundaySchool' => GroupQuery::create()->filterByType(4)->count(),
            'Groups' => GroupQuery::create()->count(),
            // Checked in, not checked out, on an active event; orphaned attendance rows would inflate it.
            'events' => EventAttendQuery::create()
                ->filterByCheckinDate(null, Criteria::NOT_EQUAL)
                ->filterByCheckoutDate(null, Criteria::EQUAL)
                ->useEventQuery()
                    ->filterByInActive(0)
                ->endUse()
                ->count(),
        ];
    }

    /**
     * Bucket a person into one of the five dashboard demographic categories
     * (unassigned, men, women, boys, girls) using the sDirRoleChild rule.
     *
     * @param list<int> $childRoleIds
     */
    public static function demographicBucket(int $gender, int $familyRoleId, array $childRoleIds): string
    {
        if ($gender !== GENDER_STATS_UNASSIGNED && in_array($familyRoleId, $childRoleIds, true)) {
            $gender += 2;
        }

        return match ($gender) {
            GENDER_STATS_MAN => 'men',
            GENDER_STATS_WOMAN => 'women',
            GENDER_STATS_BOY => 'boys',
            GENDER_STATS_GIRL => 'girls',
            default => 'unassigned',
        };
    }

    public function getDashboardStats(): array
    {
        $childRoleIds = array_map(intval(...), array_filter(explode(',', SystemConfig::getValue('sDirRoleChild')), static fn (string $v): bool => trim($v) !== ''));

        $personCount = 0;
        $ageStats = [];
        $classificationStats = [];
        $genderStats = [GENDER_STATS_UNASSIGNED => 0, GENDER_STATS_MAN => 0, GENDER_STATS_WOMAN => 0, GENDER_STATS_BOY => 0, GENDER_STATS_GIRL => 0];
        $simpleGenderStats = ['Male' => 0, 'Female' => 0, 'Unassigned' => 0];
        $genderAgeRanges = [
            GENDER_STATS_MAN => ['min' => PHP_INT_MAX, 'max' => 0],
            GENDER_STATS_WOMAN => ['min' => PHP_INT_MAX, 'max' => 0],
            GENDER_STATS_BOY => ['min' => PHP_INT_MAX, 'max' => 0],
            GENDER_STATS_GIRL => ['min' => PHP_INT_MAX, 'max' => 0],
            GENDER_STATS_UNASSIGNED => ['min' => PHP_INT_MAX, 'max' => 0]
        ];
        $familyRoleStats = [];

        $people = PersonQuery::create('per')->filterByActive()
            ->useFamilyQuery('fam', 'left join')
            ->filterByDateDeactivated(null)
            ->endUse()
            ->filterByLiving();

        foreach ($people as $person) {
            $personCount++;

            $classification = $person->getClassificationName();
            if (!array_key_exists($classification, $classificationStats)) {
                $classificationStats[$classification]['count'] = 0;
                $classificationStats[$classification]['id'] = $person->getClsId();
            }
            $classificationStats[$classification]['count']++;

            // Track raw gender (independent of age/role)
            $rawGender = $person->getGender();
            if ($rawGender === GENDER_STATS_MAN || $rawGender === GENDER_STATS_BOY) {
                $simpleGenderStats['Male']++;
            } elseif ($rawGender === GENDER_STATS_WOMAN || $rawGender === GENDER_STATS_GIRL) {
                $simpleGenderStats['Female']++;
            } else {
                $simpleGenderStats['Unassigned']++;
            }

            $gender = match (self::demographicBucket((int) $person->getGender(), (int) $person->getFmrId(), $childRoleIds)) {
                'men' => GENDER_STATS_MAN,
                'women' => GENDER_STATS_WOMAN,
                'boys' => GENDER_STATS_BOY,
                'girls' => GENDER_STATS_GIRL,
                default => GENDER_STATS_UNASSIGNED,
            };
            $genderStats[$gender]++;

            $numericAge = (int) $person->getNumericAge();
            if ($numericAge !== 0) {
                if (!array_key_exists($numericAge, $ageStats)) {
                    $ageStats[$numericAge] = 0;
                }
                $ageStats[$numericAge]++;
                
                // Track age ranges for each gender
                if ($numericAge < $genderAgeRanges[$gender]['min']) {
                    $genderAgeRanges[$gender]['min'] = $numericAge;
                }
                if ($numericAge > $genderAgeRanges[$gender]['max']) {
                    $genderAgeRanges[$gender]['max'] = $numericAge;
                }
            }

            $familyRoleGender = $person->getFamilyRoleName() . ' - ' . $person->getGenderName();
            if (!array_key_exists($familyRoleGender, $familyRoleStats)) {
                $familyRoleStats[$familyRoleGender]['count'] = 0;
                $familyRoleStats[$familyRoleGender]['genderId'] = $person->getGender();
                $familyRoleStats[$familyRoleGender]['roleId'] = $person->getFmrId();
            }
            $familyRoleStats[$familyRoleGender]['count']++;
        }
        ksort($genderStats);
        ksort($ageStats);
        array_multisort(
            array_column($classificationStats, 'id'),
            SORT_ASC,
            $classificationStats
        );
        array_multisort(
            array_column($familyRoleStats, 'roleId'),
            SORT_ASC,
            array_column($familyRoleStats, 'genderId'),
            SORT_ASC,
            $familyRoleStats
        );

        // Create age groups for the histogram (in addition to individual ages)
        $ageGroupStats = $this->getAgeGroupStats($ageStats);

        return ['personCount' => $personCount, 'classificationStats' => $classificationStats, 'genderStats' => $genderStats, 'simpleGenderStats' => $simpleGenderStats, 'ageStats' => $ageStats, 'ageGroupStats' => $ageGroupStats, 'familyRoleStats' => $familyRoleStats];
    }

    /**
     * Group ages into 10-year bands for better histogram visualization
     * while preserving individual age data for line overlay.
     */
    private function getAgeGroupStats(array $ageStats): array
    {
        $ageGroups = [];
        $bands = [
            '0-10' => [0, 10],
            '11-20' => [11, 20],
            '21-30' => [21, 30],
            '31-40' => [31, 40],
            '41-50' => [41, 50],
            '51-60' => [51, 60],
            '61-70' => [61, 70],
            '71-80' => [71, 80],
            '81+' => [81, 999]
        ];

        foreach ($bands as $label => $range) {
            $ageGroups[$label] = 0;
            foreach ($ageStats as $age => $count) {
                if ($age >= $range[0] && $age <= $range[1]) {
                    $ageGroups[$label] += $count;
                }
            }
        }

        // Remove empty groups
        $ageGroups = array_filter($ageGroups, function ($count): bool {
            return $count > 0;
        });

        return $ageGroups;
    }
}
