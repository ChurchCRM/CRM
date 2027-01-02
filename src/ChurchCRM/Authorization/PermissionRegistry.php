<?php

declare(strict_types=1);

namespace ChurchCRM\Authorization;

use Closure;

/**
 * Staff permission keys (RBAC architecture §3.1). An unknown key is absent;
 * the authorization service denies it. This registry does not decide access.
 */
final class PermissionRegistry
{
    public const string SINCE = '7.9.0';

    /** @var array<string, PermissionDefinition>|null */
    private static ?array $byKey = null;

    public static function get(string $key): ?PermissionDefinition
    {
        return self::all()[$key] ?? null;
    }

    /**
     * @return array<string, PermissionDefinition> in registration order
     */
    public static function all(): array
    {
        return self::$byKey ??= self::load();
    }

    /**
     * @return list<string>
     */
    public static function keys(): array
    {
        return array_keys(self::all());
    }

    /**
     * @return array<string, PermissionDefinition>
     */
    private static function load(): array
    {
        $definitions = [];
        foreach (self::entries() as $entry) {
            $definitions[$entry->key] = $entry;
        }

        return $definitions;
    }

    /**
     * @return list<PermissionDefinition>
     */
    private static function entries(): array
    {
        return [
            self::ordinary('directory.read', static fn (): string => gettext('View people and families')),
            self::ordinary('people.create', static fn (): string => gettext('Add people')),
            self::ordinary('families.create', static fn (): string => gettext('Add families')),
            self::ordinary('cart.to-family', static fn (): string => gettext('Make a family from the cart')),
            self::ordinary('people.update', static fn (): string => gettext('Edit people')),
            self::ordinary('families.update', static fn (): string => gettext('Edit families')),
            self::ordinary('people.properties.assign', static fn (): string => gettext('Assign properties to people')),
            self::ordinary('whycame.update', static fn (): string => gettext('Record why people came')),
            self::ordinary('people.verify', static fn (): string => gettext('Verify people and families')),
            self::ordinary('groups.member-properties.update', static fn (): string => gettext('Edit group member properties')),
            self::ordinary('people.delete', static fn (): string => gettext('Delete people')),
            self::ordinary('families.delete', static fn (): string => gettext('Delete families')),
            self::ordinary('groups.manage', static fn (): string => gettext('Manage groups')),
            self::ordinary('groups.properties.manage', static fn (): string => gettext('Manage group properties')),
            self::ordinary('sundayschool.manage', static fn (): string => gettext('Manage Sunday School')),
            self::ordinary('sundayschool.events.manage', static fn (): string => gettext('Manage Sunday School events and check-in'), 'bEnabledEvents', '7.10.0'),
            self::sensitive('finance.deposits.manage', static fn (): string => gettext('Manage deposits and payments'), 'bEnabledFinance'),
            self::sensitive('finance.pledges.manage', static fn (): string => gettext('Manage pledges'), 'bEnabledFinance'),
            self::sensitive('finance.reports.read', static fn (): string => gettext('Read finance reports'), 'bEnabledFinance'),
            self::ordinary('finance.settings.manage', static fn (): string => gettext('Change finance settings'), 'bEnabledFinance'),
            self::ordinary('fundraisers.manage', static fn (): string => gettext('Manage Fundraisers'), 'bEnabledFundraiser'),
            self::ordinary('ministries.access', static fn (): string => gettext('Open the Ministries area')),
            self::ordinary('ministries.manage', static fn (): string => gettext('Manage Ministries')),
            self::ordinary('ministries.settings.manage', static fn (): string => gettext('Change ministry settings'), since: '7.10.0'),
            self::ordinary('notes.read', static fn (): string => gettext('Read notes')),
            self::ordinary('notes.create', static fn (): string => gettext('Write notes')),
            self::ordinary('events.read', static fn (): string => gettext('View events'), 'bEnabledEvents'),
            self::ordinary('events.create', static fn (): string => gettext('Add and edit events'), 'bEnabledEvents'),
            self::ordinary('calendars.manage', static fn (): string => gettext('Manage calendars'), 'bEnabledEvents'),
            self::ordinary('places.manage', static fn (): string => gettext('Manage places')),
            self::ordinary('email.mailto', static fn (): string => gettext('Email people and groups')),
            self::ordinary('email.settings.manage', static fn (): string => gettext('Change email settings'), since: '7.10.0'),
            self::ordinary('system.admin', static fn (): string => gettext('Administer users, settings, and the system')),
            self::sensitive('system.backup', static fn (): string => gettext('Back up and restore the database'), since: '7.10.0'),
            self::ordinary('roles.assign', static fn (): string => gettext('Give roles to other users')),
            self::sensitive('export.people', static fn (): string => gettext('Export people to CSV')),
            self::sensitive('communication.log.read', static fn (): string => gettext("Read other users' email and text logs")),
            self::sensitive('notes.private.read', static fn (): string => gettext("Read other users' private notes")),
            self::ordinary('groups.roles.manage', static fn (): string => gettext('Edit the member roles of groups')),
            self::ordinary('groups.settings.manage', static fn (): string => gettext('Change Groups settings, such as group types')),
            self::ordinary('people.register.update', static fn (): string => gettext('Record church register entries')),
            self::sensitive('people.register.read', static fn (): string => gettext('Open and print the church register')),
        ];
    }

    private static function ordinary(string $key, Closure $describe, ?string $module = null, string $since = self::SINCE): PermissionDefinition
    {
        return new PermissionDefinition($key, $describe, $module, PermissionDefinition::ORDINARY, $since);
    }

    private static function sensitive(string $key, Closure $describe, ?string $module = null, string $since = self::SINCE): PermissionDefinition
    {
        return new PermissionDefinition($key, $describe, $module, PermissionDefinition::SENSITIVE, $since);
    }
}
