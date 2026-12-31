<?php

declare(strict_types=1);

namespace ChurchCRM\Authorization;

/**
 * Maps the stored custom field security option id to a registry permission.
 *
 * Ids 1-9 are the list 5 options older installs hold (ids 1-5, 7-9; id 6 was never offered); ids 10 and up are
 * permissions added to the picker. An id not listed here is not a permission: only an administrator sees the field.
 * The 7.11 cutover (#14929) drops list 5; this map stays the single reading of the stored ids.
 */
final class CustomFieldSecurity
{
    public const int DEFAULT_OPTION_ID = 1;

    private const array PERMISSIONS = [
        1 => 'directory.read',
        2 => 'system.admin',
        3 => 'people.create',
        4 => 'people.update',
        5 => 'people.delete',
        7 => 'groups.manage',
        8 => 'finance.deposits.manage',
        9 => 'notes.read',
        10 => 'families.update',
        11 => 'finance.pledges.manage',
        12 => 'finance.reports.read',
        13 => 'sundayschool.manage',
        14 => 'ministries.manage',
        15 => 'events.create',
        16 => 'email.mailto',
        17 => 'export.people',
    ];

    public static function permissionFor(?int $optionId): string
    {
        return self::PERMISSIONS[(int) $optionId] ?? 'system.admin';
    }

    public static function isKnownOption(int $optionId): bool
    {
        return isset(self::PERMISSIONS[$optionId]);
    }

    /**
     * The picker's choices, in registry order, keyed by option id.
     *
     * @return array<int, string> option id => registry label
     */
    public static function options(): array
    {
        $idByPermission = array_flip(self::PERMISSIONS);
        $options = [];
        foreach (PermissionRegistry::all() as $key => $definition) {
            if (isset($idByPermission[$key])) {
                $options[$idByPermission[$key]] = $definition->description();
            }
        }

        return $options;
    }
}
