<?php

namespace ChurchCRM\Service;

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\Classification;
use ChurchCRM\model\ChurchCRM\EventAttendQuery;
use ChurchCRM\model\ChurchCRM\EventQuery;
use ChurchCRM\model\ChurchCRM\EventTypeQuery;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\GroupQuery;
use ChurchCRM\model\ChurchCRM\Map\FamilyTableMap;
use ChurchCRM\model\ChurchCRM\Map\PersonTableMap;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\PropertyQuery;
use ChurchCRM\model\ChurchCRM\RecordPropertyQuery;
use ChurchCRM\Utils\DateTimeUtils;
use Propel\Runtime\ActiveQuery\Criteria;

/**
 * The people reports that used to be the predefined Data & Reports queries
 * (query_qry 9, 18, 22, 25, 26, 100, 201, 300, 301), rebuilt on Propel.
 *
 * Every report takes an optional classification filter (list_lst 1 plus
 * 0 = Unassigned; empty means all) and the parameters its query had.
 * Parameter definitions drive both the filter form and the validation of
 * the query string, so the form and the runner cannot drift apart.
 */
class PeopleReportService
{
    /** Reports that need access to Events. */
    public const array EVENT_REPORTS = ['missing-people', 'attendance'];

    public const UNASSIGNED_CLASSIFICATION = 0;

    /** Mailing-label modes: by person, or one per household. */
    public const LABEL_PERSON = 'indiv';
    public const LABEL_HOUSEHOLD = 'fam';

    private const int FAMILY_ROLE_HEAD = 1;
    private const int FAMILY_ROLE_SPOUSE = 2;

    /**
     * A report with 'labelGrouping' addresses its labels itself (each row carries a LabelMode);
     * on the others the user picks one label per person or per household.
     * Reports that read event attendance are only for users who can open Events.
     *
     * @return array<string, array{name: string, description: string, params: array<string, array<string, mixed>>, columns: array<string, string>, labelGrouping?: string}>
     */
    public function getReports(): array
    {
        $month = ['type' => 'month', 'label' => gettext('Month')];
        $classification = ['type' => 'classification', 'label' => gettext('Classification')];

        $reports = [
            'person-by-property' => [
                'name' => gettext('Person by Property'),
                'description' => gettext('Returns person records which are assigned the given property.'),
                'params' => [
                    'property' => ['type' => 'property', 'label' => gettext('Property'), 'required' => true],
                    'classification' => $classification,
                ],
                'columns' => ['Name' => gettext('Name'), 'Value' => gettext('Value')],
            ],
            'birthdays' => [
                'name' => gettext('Birthdays'),
                'description' => gettext('People with birthdays in a particular month'),
                'params' => ['month' => $month, 'classification' => $classification],
                'columns' => ['Day' => gettext('Day'), 'Name' => gettext('Name')],
            ],
            'membership-anniversaries' => [
                'name' => gettext('Membership Anniversaries'),
                'description' => gettext('People who joined in a particular month'),
                'params' => ['month' => $month, 'classification' => $classification],
                'columns' => ['Day' => gettext('Day'), 'Date' => gettext('Date'), 'Name' => gettext('Name')],
            ],
            'recent-friends' => [
                'name' => gettext('Recent Friends'),
                'description' => gettext('Friends who signed up in previous months'),
                'params' => [
                    'months' => ['type' => 'number', 'label' => gettext('Months'), 'help' => gettext('Number of months since becoming a friend'), 'default' => 1, 'min' => 1, 'max' => 24],
                    'classification' => $classification,
                ],
                'columns' => ['Name' => gettext('Name')],
            ],
            'missing-people' => [
                'name' => gettext('Missing People'),
                'description' => gettext('Find people who did not attend an event'),
                'params' => [
                    'events' => ['type' => 'events', 'label' => gettext('Events'), 'required' => true],
                    'classification' => $classification,
                ],
                'columns' => ['Name' => gettext('Name'), 'LastName' => gettext('Last Name')],
            ],
            'attendance' => [
                'name' => gettext('Attendance Report'),
                'description' => gettext('Who attended over a date range, with the attendance percentage of each person'),
                'params' => [
                    'eventType' => ['type' => 'eventType', 'label' => gettext('Event Type'), 'placeholder' => gettext('All Event Types')],
                    'from' => ['type' => 'date', 'label' => gettext('From Date'), 'default' => DateTimeUtils::getRelativeDate('-3 months +1 day')],
                    'to' => ['type' => 'date', 'label' => gettext('To Date'), 'default' => DateTimeUtils::getTodayDate()],
                    'group' => ['type' => 'group', 'label' => gettext('Group'), 'placeholder' => gettext('All Groups'), 'help' => gettext('With a group chosen, events linked only to other groups are not counted.')],
                    'classification' => $classification,
                    'threshold' => ['type' => 'number', 'label' => gettext('Highlight Below (%)'), 'default' => 50, 'min' => 0, 'max' => 100],
                    'belowOnly' => ['type' => 'checkbox', 'label' => gettext('Only Below Threshold')],
                ],
                'columns' => ['Name' => gettext('Name'), 'Attended' => gettext('Events Attended'), 'Total' => gettext('Total Events'), 'Percentage' => gettext('Attendance %')],
            ],
            'wedding-anniversaries' => [
                'name' => gettext('Wedding Anniversaries'),
                'description' => gettext('People with wedding anniversaries in a particular month'),
                'params' => ['month' => $month, 'classification' => $classification],
                'columns' => ['Day' => gettext('Day'), 'Date' => gettext('Date'), 'Name' => gettext('Name')],
                'labelGrouping' => gettext('One label for each couple.'),
            ],
            'people-by-grade' => [
                'name' => gettext('People by Grade'),
                'description' => gettext('People in a range of school grades, such as Kindergarten through 5th'),
                'params' => [
                    'gradeFrom' => ['type' => 'grade', 'label' => gettext('From Grade'), 'required' => true],
                    'gradeTo' => ['type' => 'grade', 'label' => gettext('Through Grade'), 'help' => gettext('Leave empty for one grade')],
                    'classification' => $classification,
                ],
                'columns' => ['Grade' => gettext('Grade'), 'Name' => gettext('Name')],
            ],
            'birthdays-anniversaries' => [
                'name' => gettext('Birthdays & Anniversaries'),
                'description' => gettext('People with birthdays or wedding anniversaries in a particular month'),
                'params' => ['month' => $month, 'classification' => $classification],
                'columns' => ['Type' => gettext('Type'), 'Day' => gettext('Day'), 'Name' => gettext('Name')],
                'labelGrouping' => gettext('Birthdays are addressed to the person and anniversaries to the couple.'),
            ],
        ];

        if (!AuthenticationManager::getCurrentUser()->canViewEvents()) {
            $reports = array_diff_key($reports, array_flip(self::EVENT_REPORTS));
        }

        return $reports;
    }

    public function getReport(string $slug): ?array
    {
        return $this->getReports()[$slug] ?? null;
    }

    /**
     * @return array<int, string> month number => localized name
     */
    public function getMonthNames(): array
    {
        return [
            1 => gettext('January'), 2 => gettext('February'), 3 => gettext('March'),
            4 => gettext('April'), 5 => gettext('May'), 6 => gettext('June'),
            7 => gettext('July'), 8 => gettext('August'), 9 => gettext('September'),
            10 => gettext('October'), 11 => gettext('November'), 12 => gettext('December'),
        ];
    }

    public function getNextMonth(): int
    {
        return DateTimeUtils::getCurrentMonth() % 12 + 1;
    }

    /**
     * @return array<int, string> classification id => name, Unassigned last
     */
    public function getClassificationOptions(): array
    {
        $options = [];
        foreach (Classification::getAll() as $classification) {
            $options[(int) $classification->getOptionId()] = $classification->getOptionName();
        }
        $options[self::UNASSIGNED_CLASSIFICATION] = gettext('Unassigned');

        return $options;
    }

    /**
     * @return array<int, string>
     */
    public function getPropertyOptions(): array
    {
        $options = [];
        foreach (PropertyQuery::create()->filterByProClass('p')->filterByProActive(true)->orderByProName()->find() as $property) {
            $options[(int) $property->getProId()] = gettext($property->getProName());
        }

        return $options;
    }

    /**
     * @return array<int, string>
     */
    public function getEventOptions(): array
    {
        $options = [];
        foreach (EventQuery::create()->orderByStart(Criteria::DESC)->find() as $event) {
            $options[(int) $event->getId()] = $event->getTitle() . ' (' . $event->getStart('Y-m-d') . ')';
        }

        return $options;
    }

    /**
     * @return array<int, string>
     */
    public function getEventTypeOptions(): array
    {
        $options = [];
        foreach (EventTypeQuery::create()->orderByName()->find() as $type) {
            $options[(int) $type->getId()] = $type->getName();
        }

        return $options;
    }

    /**
     * @return array<int, string>
     */
    public function getGroupOptions(): array
    {
        $options = [];
        foreach (GroupQuery::create()->orderByName()->find() as $group) {
            $options[(int) $group->getId()] = $group->getName();
        }

        return $options;
    }

    /**
     * Options for a parameter type, so the form and the validator share one list.
     *
     * @return array<int, string>
     */
    public function getOptionsForType(string $type): array
    {
        return match ($type) {
            'month' => $this->getMonthNames(),
            'classification' => $this->getClassificationOptions(),
            'property' => $this->getPropertyOptions(),
            'events' => $this->getEventOptions(),
            'eventType' => $this->getEventTypeOptions(),
            'group' => $this->getGroupOptions(),
            'grade' => GradeService::names(),
            default => [],
        };
    }

    /**
     * Normalize raw query-string input to typed parameter values.
     *
     * @param array<string, mixed> $input
     * @return array{values: array<string, mixed>, missing: string[]}
     */
    public function resolveParams(string $slug, array $input): array
    {
        $report = $this->getReport($slug);
        if ($report === null) {
            return ['values' => [], 'missing' => []];
        }

        $values = [];
        $missing = [];
        foreach ($report['params'] as $key => $param) {
            $raw = $input[$key] ?? null;
            switch ($param['type']) {
                case 'month':
                    $month = (int) ($raw ?? 0);
                    $values[$key] = ($month >= 1 && $month <= 12) ? $month : $this->getNextMonth();
                    break;
                case 'checkbox':
                    $values[$key] = $raw === '1';
                    break;
                case 'date':
                    $values[$key] = DateTimeUtils::parseIsoDate($raw) ?: $param['default'];
                    break;
                case 'number':
                    $number = is_numeric($raw) ? (int) $raw : (int) $param['default'];
                    $values[$key] = max((int) $param['min'], min((int) $param['max'], $number));
                    break;
                case 'classification':
                case 'events':
                    $allowed = array_keys($this->getOptionsForType($param['type']));
                    $values[$key] = $this->filterIds($raw, $allowed);
                    if (!empty($param['required']) && $values[$key] === []) {
                        $missing[] = $key;
                    }
                    break;
                default:
                    $allowed = array_keys($this->getOptionsForType($param['type']));
                    $id = is_numeric($raw) ? (int) $raw : null;
                    $values[$key] = ($id !== null && in_array($id, $allowed, true)) ? $id : null;
                    if (!empty($param['required']) && $values[$key] === null) {
                        $missing[] = $key;
                    }
            }
        }

        if (isset($values['from'], $values['to']) && $values['from'] > $values['to']) {
            [$values['from'], $values['to']] = [$values['to'], $values['from']];
        }

        return ['values' => $values, 'missing' => $missing];
    }

    /**
     * @param array<string, mixed> $values resolved by resolveParams()
     * @return array<int, array<string, mixed>> rows with Id, Name and the report's columns
     */
    public function run(string $slug, array $values): array
    {
        $classifications = $values['classification'] ?? [];

        return match ($slug) {
            'person-by-property' => $this->personByProperty((int) $values['property'], $classifications),
            'birthdays' => $this->birthdays((int) $values['month'], $classifications),
            'membership-anniversaries' => $this->membershipAnniversaries((int) $values['month'], $classifications),
            'recent-friends' => $this->recentFriends((int) $values['months'], $classifications),
            'missing-people' => $this->missingPeople($values['events'], $classifications),
            'attendance' => $this->attendance($values, false)['rows'],
            'wedding-anniversaries' => $this->weddingAnniversaries((int) $values['month'], $classifications),
            'birthdays-anniversaries' => $this->birthdaysAndAnniversaries((int) $values['month'], $classifications),
            'people-by-grade' => $this->peopleByGrade((int) $values['gradeFrom'], $values['gradeTo'], $classifications),
            default => [],
        };
    }

    /**
     * The attendance report with its totals and weekly counts. Everyone active and living who
     * matches the group and classification is counted, including those who never attended.
     * 'belowOnly' narrows the rows, not the totals.
     *
     * @param array<string, mixed> $values resolved by resolveParams()
     *
     * @return array{rows: array<int, array<string, mixed>>, people: int, totalEvents: int, attendedOnce: int, average: int, belowThreshold: int, weeks: list<array{start: string, attendees: int}>}
     */
    public function attendance(array $values, bool $withWeeks = true): array
    {
        $query = PersonQuery::create()->filterByLiving()->orderByLastName()->orderByFirstName();
        if (($values['group'] ?? null) !== null) {
            $query->usePerson2group2roleP2g2rQuery()
                    ->filterByGroupId($values['group'])
                ->endUse();
        }
        $people = $this->applyClassification($query, $values['classification'] ?? [])->find();

        $personIds = [];
        foreach ($people as $person) {
            $personIds[] = (int) $person->getId();
        }
        $summary = (new AttendanceService())->summarize($values['from'], $values['to'], $values['eventType'] ?? null, $values['group'] ?? null, $personIds, $withWeeks);
        $total = $summary['totalEvents'];
        $inactiveFamilies = $this->inactiveFamilyIds($people);

        $rows = [];
        $attendances = 0;
        $attendedOnce = 0;
        $belowThreshold = 0;
        foreach ($total > 0 ? $people : [] as $person) {
            $attended = $summary['attendedByPerson'][(int) $person->getId()] ?? 0;
            $percentage = self::attendancePercentage($attended, $total);
            $below = $percentage < $values['threshold'];
            $attendances += $attended;
            $attendedOnce += $attended > 0 ? 1 : 0;
            $belowThreshold += $below ? 1 : 0;
            $rows[] = $this->row($person, [
                'Attended' => $attended,
                'Total' => $total,
                'Percentage' => $percentage . '%',
                'BelowThreshold' => $below,
                'FamilyInactive' => isset($inactiveFamilies[(int) $person->getFamId()]),
            ]);
        }
        $peopleCount = count($rows);
        $average = self::averageAttendancePercentage($attendances, $peopleCount, $total);
        if (!empty($values['belowOnly'])) {
            $rows = array_values(array_filter($rows, static fn (array $row): bool => $row['BelowThreshold']));
        }

        return [
            'rows' => $rows,
            'people' => $peopleCount,
            'totalEvents' => $total,
            'attendedOnce' => $attendedOnce,
            'average' => $average,
            'belowThreshold' => $belowThreshold,
            'weeks' => $summary['weeks'],
        ];
    }

    /**
     * @param iterable<Person> $people
     *
     * @return array<int, true> keyed by the id of each deactivated family among theirs
     */
    private function inactiveFamilyIds(iterable $people): array
    {
        $familyIds = [];
        foreach ($people as $person) {
            $familyIds[(int) $person->getFamId()] = true;
        }
        if ($familyIds === []) {
            return [];
        }
        $inactive = FamilyQuery::create()
            ->filterById(array_keys($familyIds), Criteria::IN)
            ->filterByDateDeactivated(null, Criteria::ISNOTNULL)
            ->select(['Id'])
            ->find();

        $ids = [];
        foreach ($inactive as $familyId) {
            $ids[(int) $familyId] = true;
        }

        return $ids;
    }

    /**
     * Whole-number attendance percentage, rounded down so the shown percentage
     * and the below-threshold badge always agree.
     */
    public static function attendancePercentage(int $attended, int $total): int
    {
        return intdiv($attended * 100, $total);
    }

    /**
     * Average attendance across everyone in the report, rounded down like each row so the
     * tile never shows 100% while someone is still missing an event.
     */
    public static function averageAttendancePercentage(int $attendances, int $people, int $totalEvents): int
    {
        if ($people === 0 || $totalEvents === 0) {
            return 0;
        }

        return self::attendancePercentage($attendances, $people * $totalEvents);
    }

    /**
     * Who gets a mailing label when a report is printed as labels (#10343): person id =>
     * label modes. A row keeps its own LabelMode; other rows get $defaultMode. Someone in
     * the report twice, such as a birthday and an anniversary in the same month, gets both.
     * An anniversary's household label lists both spouses (heads and spouses of the family).
     * Empty when the report is unknown or a required filter is missing.
     *
     * @param array<string, mixed> $input query-string values, as for resolveParams()
     * @return array<int, string[]>
     */
    public function labelEntries(string $slug, array $input, string $defaultMode): array
    {
        if ($this->getReport($slug) === null) {
            return [];
        }
        ['values' => $values, 'missing' => $missing] = $this->resolveParams($slug, $input);
        if ($missing !== []) {
            return [];
        }

        $entries = [];
        $anniversaryFamilies = [];
        foreach ($this->run($slug, $values) as $row) {
            $mode = $row['LabelMode'] ?? $defaultMode;
            $entries[(int) $row['Id']][$mode] = $mode;
            if (($row['LabelMode'] ?? null) === self::LABEL_HOUSEHOLD) {
                $anniversaryFamilies[(int) $row['FamilyId']] = true;
            }
        }

        // The classification filter picks the couples; the label names both spouses even
        // when the filter matched only one of them.
        if ($anniversaryFamilies !== []) {
            $couple = PersonQuery::create()->filterByActive()
                ->filterByFamId(array_keys($anniversaryFamilies), Criteria::IN)
                ->filterByFmrId([self::FAMILY_ROLE_HEAD, self::FAMILY_ROLE_SPOUSE])
                ->select(['Id'])
                ->find();
            foreach ($couple as $personId) {
                $entries[(int) $personId][self::LABEL_HOUSEHOLD] = self::LABEL_HOUSEHOLD;
            }
        }

        return array_map(array_values(...), $entries);
    }

    /**
     * @param int[] $classifications
     */
    private function personByProperty(int $propertyId, array $classifications): array
    {
        $valuesByPerson = [];
        $assignments = RecordPropertyQuery::create()->filterByPropertyId($propertyId)
            ->usePropertyQuery()->filterByProClass('p')->filterByProActive(true)->endUse()->find();
        foreach ($assignments as $assignment) {
            $valuesByPerson[(int) $assignment->getRecordId()] = (string) $assignment->getPropertyValue();
        }
        if ($valuesByPerson === []) {
            return [];
        }

        $query = PersonQuery::create()->filterById(array_keys($valuesByPerson))->orderByLastName()->orderByFirstName();
        $rows = [];
        foreach ($this->applyClassification($query, $classifications)->find() as $person) {
            $rows[] = $this->row($person, ['Value' => $valuesByPerson[(int) $person->getId()]]);
        }

        return $rows;
    }

    /**
     * Everyone living whose grade lies between two grades in list order, either way round.
     */
    private function peopleByGrade(int $fromId, ?int $toId, array $classifications): array
    {
        $names = GradeService::names();
        $gradeIds = array_keys($names);
        $from = array_search($fromId, $gradeIds, true);
        $to = array_search($toId ?? $fromId, $gradeIds, true);
        if ($from === false || $to === false) {
            return [];
        }
        $inRange = array_slice($gradeIds, min($from, $to), abs($to - $from) + 1);
        $position = array_flip($gradeIds);

        $query = PersonQuery::create()
            ->filterByGradeId($inRange, Criteria::IN)
            ->filterByDateDeceased(null, Criteria::ISNULL)
            ->orderByLastName()
            ->orderByFirstName();
        $people = iterator_to_array($this->applyClassification($query, $classifications)->find());
        usort($people, static fn (Person $a, Person $b): int => $position[$a->getGradeId()] <=> $position[$b->getGradeId()]);

        return array_map(fn (Person $person): array => $this->row($person, ['Grade' => $names[$person->getGradeId()]]), $people);
    }

    // Birthdays and Recent Friends are follow-up lists and leave deceased people out. Person by Property
    // and the anniversary reports keep them: a property or a past anniversary stays on the record.
    private function birthdays(int $month, array $classifications): array
    {
        $query = PersonQuery::create()->filterByLiving()->filterByBirthMonth($month)->orderByBirthDay()->orderByLastName()->orderByFirstName();
        $rows = [];
        foreach ($this->applyClassification($query, $classifications)->find() as $person) {
            $rows[] = $this->row($person, ['Day' => (int) $person->getBirthDay()]);
        }

        return $rows;
    }

    private function membershipAnniversaries(int $month, array $classifications): array
    {
        $query = PersonQuery::create()
            ->filterByMembershipDate(null, Criteria::ISNOTNULL)
            ->where('MONTH(' . PersonTableMap::COL_PER_MEMBERSHIPDATE . ') = ?', $month, \PDO::PARAM_INT)
            ->orderByMembershipDate()
            ->orderByLastName();
        $rows = [];
        foreach ($this->applyClassification($query, $classifications)->find() as $person) {
            $date = $person->getMembershipDate();
            $rows[] = $this->row($person, [
                'Day' => (int) $date->format('j'),
                'Date' => $date->format('Y-m-d'),
            ]);
        }

        return $rows;
    }

    private function recentFriends(int $months, array $classifications): array
    {
        $cutoff = DateTimeUtils::getToday()->modify('-' . $months . ' months');
        $query = PersonQuery::create()
            ->filterByLiving()
            ->filterByFriendDate($cutoff, Criteria::GREATER_THAN)
            ->orderByFriendDate(Criteria::DESC)
            ->orderByLastName();

        return $this->rows($this->applyClassification($query, $classifications)->find());
    }

    /**
     * @param int[] $eventIds
     */
    private function missingPeople(array $eventIds, array $classifications): array
    {
        $attended = EventAttendQuery::create()
            ->filterByEventId($eventIds)
            ->select('PersonId')
            ->find()
            ->toArray();
        $attended = array_values(array_unique(array_map(intval(...), $attended)));

        // A follow-up list: deceased people are left out, as mailing labels already do.
        $query = PersonQuery::create()->filterByLiving()->leftJoinWithFamily()->orderByLastName()->orderByFirstName();
        if ($attended !== []) {
            $query->filterById($attended, Criteria::NOT_IN);
        }

        $rows = [];
        foreach ($this->applyClassification($query, $classifications)->find() as $person) {
            $rows[] = $this->row($person, [
                'LastName' => $person->getLastName(),
                'InactiveFamily' => $person->getFamily()?->isActive() === false,
            ]);
        }

        return $rows;
    }

    private function weddingAnniversaries(int $month, array $classifications): array
    {
        $rows = $this->anniversaryRows($month, $classifications);
        usort($rows, static fn (array $a, array $b): int => [$a['Day'], $a['SortName']] <=> [$b['Day'], $b['SortName']]);

        return array_map(static function (array $row): array {
            unset($row['SortName']);
            return $row;
        }, $rows);
    }

    private function birthdaysAndAnniversaries(int $month, array $classifications): array
    {
        $rows = [];
        $query = PersonQuery::create()->filterByLiving()->filterByBirthMonth($month)->filterByBirthDay(0, Criteria::GREATER_THAN);
        foreach ($this->applyClassification($query, $classifications)->find() as $person) {
            $rows[] = $this->row($person, ['Type' => gettext('Birthday'), 'Day' => (int) $person->getBirthDay(), 'SortName' => $person->getLastName() . ' ' . $person->getFirstName(), 'LabelMode' => self::LABEL_PERSON]);
        }
        foreach ($this->anniversaryRows($month, $classifications) as $row) {
            $rows[] = ['Type' => gettext('Anniversary')] + $row;
        }
        usort($rows, static fn (array $a, array $b): int => [$a['Day'], $a['Type'], $a['SortName']] <=> [$b['Day'], $b['Type'], $b['SortName']]);

        return array_map(static function (array $row): array {
            unset($row['SortName']);
            return $row;
        }, $rows);
    }

    /**
     * Heads and spouses whose family wedding date falls in the month.
     */
    private function anniversaryRows(int $month, array $classifications): array
    {
        $query = PersonQuery::create()
            ->filterByFmrId([self::FAMILY_ROLE_HEAD, self::FAMILY_ROLE_SPOUSE])
            ->useFamilyQuery(null, Criteria::INNER_JOIN)
                ->filterByWeddingDate(null, Criteria::ISNOTNULL)
                ->where('MONTH(' . FamilyTableMap::COL_FAM_WEDDINGDATE . ') = ?', $month, \PDO::PARAM_INT)
            ->endUse()
            ->joinWith('Family');
        $rows = [];
        foreach ($this->applyClassification($query, $classifications)->find() as $person) {
            $date = $person->getFamily()->getWeddingDate();
            $rows[] = $this->row($person, [
                'Day' => (int) $date->format('j'),
                'Date' => $date->format('Y-m-d'),
                'SortName' => $person->getLastName() . ' ' . $person->getFirstName(),
                'LabelMode' => self::LABEL_HOUSEHOLD,
            ]);
        }

        return $rows;
    }

    /**
     * @param int[] $classifications empty = no filter
     */
    private function applyClassification(PersonQuery $query, array $classifications): PersonQuery
    {
        if ($classifications !== []) {
            $query->filterByClsId($classifications, Criteria::IN);
        }

        return $query->filterByActive();
    }

    /**
     * @param iterable<Person> $people
     */
    private function rows(iterable $people): array
    {
        $rows = [];
        foreach ($people as $person) {
            $rows[] = $this->row($person);
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $columns
     */
    private function row(Person $person, array $columns = []): array
    {
        return [
            'Id' => (int) $person->getId(),
            'FamilyId' => (int) $person->getFamId(),
            'Name' => $person->getFullName(),
        ] + $columns;
    }

    /**
     * @param mixed $raw query-string value, scalar or array
     * @param int[] $allowed
     * @return int[]
     */
    private function filterIds(mixed $raw, array $allowed): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }
        $ids = [];
        foreach ((array) $raw as $value) {
            if (is_numeric($value) && in_array((int) $value, $allowed, true)) {
                $ids[] = (int) $value;
            }
        }

        return array_values(array_unique($ids));
    }
}
