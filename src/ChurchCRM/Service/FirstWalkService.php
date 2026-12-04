<?php

namespace ChurchCRM\Service;

use ChurchCRM\Config\Menu\MenuItem;
use ChurchCRM\model\ChurchCRM\PersonSignin;
use ChurchCRM\model\ChurchCRM\PersonSigninQuery;
use ChurchCRM\model\ChurchCRM\User;

/**
 * The welcome tour: a walk through the menu after a first sign-in.
 *
 * Its state is a step number while the tour is running, then "finished" or
 * "skipped". No state means the tour never started. A staff account keeps it as
 * a user setting; a Member Portal member keeps it on their sign-in row.
 */
class FirstWalkService
{
    public const SETTING = 'ui.first.walk';
    public const FIRST_STEP = '0';
    public const VALUE_PATTERN = '/^(\d{1,2}|finished|skipped)$/';

    public static function startForNewAccount(User $user): void
    {
        if ($user->getSetting(self::SETTING) === null) {
            $user->setSetting(self::SETTING, self::FIRST_STEP);
        }
    }

    public static function isValidValue(string $value): bool
    {
        return preg_match(self::VALUE_PATTERN, $value) === 1;
    }

    public static function stateForPerson(int $personId): string
    {
        return (string) PersonSigninQuery::create()->findPk($personId)?->getFirstWalk();
    }

    public static function saveForPerson(int $personId, string $value): void
    {
        $state = PersonSigninQuery::create()->findPk($personId) ?? (new PersonSignin())->setPersonId($personId);
        $state->setFirstWalk($value)->save();
    }

    /** The step to show, or null when the tour is not running. */
    public static function currentStep(string $state, int $stepCount): ?int
    {
        if ($stepCount === 0 || !ctype_digit($state)) {
            return null;
        }

        return min((int) $state, $stepCount - 1);
    }

    /**
     * One step for each top-level menu entry the signed-in user sees, in menu order.
     *
     * @param array<array-key, MenuItem> $menu
     *
     * @return list<array{name: string, description: string, url: string, icon: string}>
     */
    public static function staffSteps(array $menu): array
    {
        $descriptions = [
            'Dashboard' => gettext('Your church at a glance: counts, upcoming events and recent activity.'),
            'Calendar' => gettext('Birthdays, anniversaries and church events on one calendar.'),
            'People' => gettext('Every person and family, with their contact details, notes and history in one place.'),
            'Groups' => gettext('Small groups, classes and teams: who is in them and who leads them.'),
            'SundaySchool' => gettext('Classes, their teachers and students, and class attendance.'),
            'Communication' => gettext('Email and text messages to the people in your church.'),
            'Events' => gettext('Services and events, attendance and check-in.'),
            'Ministries' => gettext('Ministry teams, volunteer positions and serving schedules.'),
            'Deposits' => gettext('Giving, pledges, deposits and statements.'),
            'Fundraiser' => gettext('Fundraisers, their donated items, buyers and statements.'),
            'Reports' => gettext('The lists and summaries you print and share.'),
            'Admin' => gettext('Settings, users, imports and the tools that run the system.'),
        ];

        $steps = [];
        foreach ($menu as $key => $item) {
            if (!$item->isVisible()) {
                continue;
            }
            $steps[] = [
                'name' => (string) $item->getName(),
                'description' => $descriptions[$key] ?? gettext('Pages added by a plugin on this system.'),
                'url' => self::firstPage($item),
                'icon' => 'fa-solid ' . $item->getIcon(),
            ];
        }

        return $steps;
    }

    /**
     * One step for each Member Portal navigation entry.
     *
     * @param list<array{id: string, label: string, url: string, icon: string}> $nav
     *
     * @return list<array{name: string, description: string, url: string, icon: string}>
     */
    public static function portalSteps(array $nav): array
    {
        $descriptions = [
            'home' => gettext('Your starting page, with what is coming up for you.'),
            'calendar' => gettext('Church events and when they happen.'),
            'volunteer' => gettext('When you are serving, and where help is needed.'),
            'teams' => gettext('The teams you lead, their members and schedules.'),
            'directory' => gettext('People and families in the church directory.'),
            'giving' => gettext('The giving history of your family.'),
            'family' => gettext('The members of your family and their contact details.'),
            'profile' => gettext('Your own name, contact details and photo.'),
        ];

        return array_map(static fn (array $entry): array => [
            'name' => $entry['label'],
            'description' => $descriptions[$entry['id']] ?? gettext('More from your church.'),
            'url' => $entry['url'],
            'icon' => $entry['icon'],
        ], array_values($nav));
    }

    private static function firstPage(MenuItem $item): string
    {
        $url = (string) $item->getURI();
        if ($url !== '') {
            return $url;
        }
        foreach ($item->getSubItems() as $subItem) {
            if ($subItem->isVisible()) {
                return self::firstPage($subItem);
            }
        }

        return '';
    }
}
