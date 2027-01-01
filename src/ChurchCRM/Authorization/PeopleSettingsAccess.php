<?php

declare(strict_types=1);

namespace ChurchCRM\Authorization;

use ChurchCRM\model\ChurchCRM\FamilyCustomMasterQuery;
use ChurchCRM\model\ChurchCRM\PersonCustomMasterQuery;
use ChurchCRM\model\ChurchCRM\User;

/**
 * What people.settings.manage opens (#14933): the People Settings page, its settings, and the
 * people lists it links to (family roles, classifications, person and family properties, person
 * and family custom fields, important date types). Administrators keep all of it. Grades, grade
 * promotion and the Member Portal stay with administrators.
 */
final class PeopleSettingsAccess
{
    public const string PERMISSION = 'people.settings.manage';

    public const int CLASSIFICATIONS_LIST = 1;

    public const int FAMILY_ROLES_LIST = 2;

    /** The section of the People Settings page that stays with administrators. */
    public const string ADMIN_ONLY_SECTION = 'peopleGrades';

    /** People Settings page section => the settings it shows, in display order. */
    public const array SECTIONS = [
        'peopleNewMembers' => [
            'sNewPersonNotificationRecipientIDs', 'IncludeDataInNewPersonNotifications', 'sGreeterCustomMsg1', 'sGreeterCustomMsg2',
            'sDefaultCountry', 'sDefaultState', 'sDefaultCity', 'sDefaultZip',
        ],
        'peoplePeople' => [
            'iPersonNameStyle', 'iPersonInitialStyle', 'bHidePersonAddress', 'bHideFriendDate', 'bHideDeceasedFromDirectory',
        ],
        'peopleFamilies' => [
            'sDirRoleHead', 'sDirRoleSpouse', 'sDirRoleChild', 'bHideWeddingDate', 'bHideFamilyNewsletter', 'bForceUppercaseZip',
        ],
        'peopleGrades' => [
            'iGradePromotionMonth', 'iGradePromotionDay',
        ],
        'peopleMap' => [
            'iMapZoom', 'sMapTileUrl', 'bHideLatLon', 'sGeocoderProviders', 'bSuggestAddressCorrections',
        ],
        'peopleDirectory' => [
            'sDirectoryDisclaimer1', 'sDirectoryDisclaimer2',
        ],
        'peopleConfirmation' => [
            'sDear', 'sConfirm1', 'sConfirm2', 'sConfirm3', 'sConfirm4', 'sConfirm5', 'sConfirm6', 'sConfirmSincerely', 'sConfirmSigner',
        ],
    ];

    /** Church address values the "Copy from Church Info" button reads. Only administrators change them. */
    public const array CHURCH_ADDRESS_READ_KEYS = ['sChurchCountry', 'sChurchState', 'sChurchCity', 'sChurchZip'];

    private const int CUSTOM_LIST_TYPE_ID = 12;

    /**
     * The settings people.settings.manage may read and change.
     *
     * @return list<string>
     */
    public static function configKeys(): array
    {
        $keys = [];
        foreach (self::SECTIONS as $section => $sectionKeys) {
            if ($section !== self::ADMIN_ONLY_SECTION) {
                array_push($keys, ...$sectionKeys);
            }
        }

        return $keys;
    }

    /** Administrators, or a login whose roles grant people.settings.manage (V1 administrators keep it through the fallback). */
    public static function canManage(User $user): bool
    {
        return $user->isAdmin() || $user->canManagePeopleSettings();
    }

    /** Classifications, family roles, and the option list of a person or family custom drop-down field. */
    public static function isPeopleList(int $listId): bool
    {
        return in_array($listId, [self::CLASSIFICATIONS_LIST, self::FAMILY_ROLES_LIST], true)
            || self::isPersonCustomList($listId)
            || self::isFamilyCustomList($listId);
    }

    public static function isPersonCustomList(int $listId): bool
    {
        return $listId > 0 && PersonCustomMasterQuery::create()
            ->filterByTypeId(self::CUSTOM_LIST_TYPE_ID)
            ->filterBySpecial($listId)
            ->exists();
    }

    public static function isFamilyCustomList(int $listId): bool
    {
        return $listId > 0 && FamilyCustomMasterQuery::create()
            ->filterByTypeId(self::CUSTOM_LIST_TYPE_ID)
            ->filterByCustomSpecial($listId)
            ->exists();
    }
}
