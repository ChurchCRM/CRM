<?php

namespace ChurchCRM\Service;

use ChurchCRM\model\ChurchCRM\GroupQuery;
use ChurchCRM\model\ChurchCRM\ListOptionQuery;
use ChurchCRM\model\ChurchCRM\Person2group2roleP2g2rQuery;

/**
 * Class attendance sheet: for each Sunday School class, a grid of its students and teachers
 * against the class days of the school year, one a week.
 */
class ClassAttendanceService
{
    public const MAX_SUNDAYS = 60;
    public const MAX_EXTRA_ROWS = 50;
    private const int SUNDAY_SCHOOL_GROUP_TYPE = 4;
    private const int PAGE_WIDTH_MM = 245;
    private const int NAME_WIDTH_MM = 55;
    private const int PHOTO_WIDTH_MM = 10;
    private const int MAX_DAY_WIDTH_MM = 7;

    /**
     * The class days from $first to $last (inclusive, one week apart), each flagged when there is no class.
     * The first one is the first $meetingDay on or after $first.
     *
     * @param string[] $noSchool dates as Y-m-d
     * @param string $meetingDay one of RecurrenceDateGenerator::WEEKDAYS
     * @return array<int, array{day: string, month: string, label: string, closed: bool}>
     */
    public static function sundays(string $first, string $last, array $noSchool, string $meetingDay = 'Sunday'): array
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $first);
        $end = \DateTimeImmutable::createFromFormat('!Y-m-d', $last);
        if ($date === false || $end === false) {
            return [];
        }

        $date = $date->modify($meetingDay);
        $labels = self::monthLabels();
        $sundays = [];
        while ($date <= $end && count($sundays) < self::MAX_SUNDAYS) {
            $sundays[] = [
                'day' => $date->format('d'),
                'month' => $date->format('Y-m'),
                'label' => $labels[(int) $date->format('n')],
                'closed' => in_array($date->format('Y-m-d'), $noSchool, true),
            ];
            $date = $date->modify('+7 days');
        }

        return $sundays;
    }

    /**
     * Translated month names cut to three letters, or more where two months share a prefix (Juin, Juillet).
     *
     * @return array<int, string> keyed by month number
     */
    private static function monthLabels(): array
    {
        $names = [];
        for ($month = 1; $month <= 12; $month++) {
            $names[$month] = gettext(date('F', mktime(0, 0, 0, $month, 1)));
        }

        $labels = [];
        foreach ($names as $month => $name) {
            $length = 3;
            $sharing = fn (int $length): int => count(array_filter($names, fn (string $other): bool => mb_substr($other, 0, $length) === mb_substr($name, 0, $length)));
            while ($length < mb_strlen($name) && $sharing($length) > 1) {
                $length++;
            }
            $labels[$month] = mb_substr($name, 0, $length);
        }

        return $labels;
    }

    /**
     * Month headings, each spanning its run of class days.
     *
     * @param array<int, array{month: string, label: string}> $sundays
     * @return array<int, array{label: string, span: int}>
     */
    public static function months(array $sundays): array
    {
        $months = [];
        $previous = null;
        foreach ($sundays as $sunday) {
            if ($sunday['month'] !== $previous) {
                $months[] = ['label' => $sunday['label'], 'span' => 0];
            }
            $months[count($months) - 1]['span']++;
            $previous = $sunday['month'];
        }

        return $months;
    }

    /**
     * Column widths in mm so the grid fits the page: the name column, the photo column, one column per class day.
     *
     * @return array{name: int, photo: int, day: float}
     */
    public static function columnWidths(int $sundayCount, bool $withPictures): array
    {
        $photo = $withPictures ? self::PHOTO_WIDTH_MM : 0;
        $room = self::PAGE_WIDTH_MM - self::NAME_WIDTH_MM - $photo;
        $day = $sundayCount > 0 ? min(self::MAX_DAY_WIDTH_MM, floor($room / $sundayCount * 10) / 10) : self::MAX_DAY_WIDTH_MM;

        return ['name' => self::NAME_WIDTH_MM, 'photo' => $photo, 'day' => $day];
    }

    /**
     * @param int[] $groupIds
     * @return array<int, array{name: string, teachers: string, liaisons: string, tables: array<int, array{title: string, rows: array, extra: int}>}>
     */
    public static function classes(array $groupIds, bool $allRoles, bool $withPictures, int $extraStudents, int $extraTeachers): array
    {
        $extraStudents = max(0, min(self::MAX_EXTRA_ROWS, $extraStudents));
        $extraTeachers = max(0, min(self::MAX_EXTRA_ROWS, $extraTeachers));

        $classes = [];
        foreach ($groupIds as $groupId) {
            $group = GroupQuery::create()->filterByType(self::SUNDAY_SCHOOL_GROUP_TYPE)->findOneById($groupId);
            if ($group === null) {
                continue;
            }

            $roleNames = [];
            foreach (ListOptionQuery::create()->filterById($group->getRoleListId())->find() as $option) {
                $roleNames[$option->getOptionId()] = $option->getOptionName();
            }

            $memberships = Person2group2roleP2g2rQuery::create()
                ->filterByGroupId($group->getId())
                ->joinWithPerson()
                ->usePersonQuery()
                    ->orderByLastName()
                    ->orderByFirstName()
                ->endUse()
                ->find();

            $students = [];
            $teachers = [];
            $everyone = [];
            $liaisons = [];
            foreach ($memberships as $membership) {
                $person = $membership->getPerson();
                $row = ['name' => $person->getFullName()] + ($withPictures ? ReportPhoto::forPerson($person) : ['photo' => '', 'initials' => '']);
                $everyone[] = $row;

                // Role option names are stored untranslated, so compare them to the stored names, never to gettext().
                $role = $roleNames[$membership->getRoleId()] ?? '';
                if ($role === 'Teacher') {
                    $teachers[] = $row;
                } elseif ($role === 'Student') {
                    $students[] = $row;
                } elseif ($role === 'Liaison') {
                    $liaisons[] = trim($person->getFullName() . ' ' . $person->getFamily()?->getHomePhone());
                }
            }

            if ($allRoles) {
                $tables = [['title' => gettext('All Members'), 'rows' => $everyone, 'extra' => $extraStudents + $extraTeachers]];
            } else {
                $tables = [
                    ['title' => gettext('Students'), 'rows' => $students, 'extra' => $extraStudents],
                    ['title' => gettext('Teachers'), 'rows' => $teachers, 'extra' => $extraTeachers],
                ];
            }

            $classes[] = [
                'name' => (string) $group->getName(),
                'teachers' => $allRoles ? '' : implode(', ', array_column($teachers, 'name')),
                'liaisons' => $allRoles ? '' : implode(', ', $liaisons),
                'tables' => $tables,
            ];
        }

        return $classes;
    }
}
