<?php

namespace ChurchCRM\Service;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\model\ChurchCRM\DepositQuery;
use ChurchCRM\model\ChurchCRM\EventQuery;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\GroupQuery;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\PledgeQuery;
use ChurchCRM\Utils\VersionUtils;

/**
 * The setup window of a new install, for getting its data in.
 * The window is open for iSetupDashboardDays after the first install,
 * until an administrator finishes setup.
 */
class InstallSetupService
{
    public const DAYS_SETTING = 'iSetupDashboardDays';
    public const FINISHED_SETTING = 'bSetupFinished';
    public const CHURCHINFO_MOVE_SESSION_KEY = 'churchInfoMovePending';

    public static function isWindowOpen(): bool
    {
        if (SystemConfig::getBooleanValue(self::FINISHED_SETTING)) {
            return false;
        }
        $installed = VersionUtils::getFirstInstallDate();
        $days = SystemConfig::getIntValue(self::DAYS_SETTING);

        return $installed !== null && $days > 0 && time() < $installed->getTimestamp() + $days * 86400;
    }

    public static function isDemoDataLoaded(): bool
    {
        return SystemConfig::getValue('sInstallDataProfile') === 'demo';
    }

    /** The demo congregation is loaded but its giving import failed and left no giving records. */
    public static function isDemoGivingIncomplete(): bool
    {
        return self::isDemoDataLoaded() && PledgeQuery::create()->count() === 0;
    }

    /** No church name yet: the install has neither demo data, a restored backup, nor its own church information. */
    public static function needsChurchSetup(): bool
    {
        return SystemConfig::getValue('sChurchName') === '';
    }

    public static function canMoveFromChurchInfo(): bool
    {
        return self::isWindowOpen()
            && self::needsChurchSetup()
            && !self::isDemoDataLoaded()
            && !PersonQuery::create()->filterById(1, '<>')->exists()
            && !FamilyQuery::create()->exists()
            && !GroupQuery::create()->exists()
            && !EventQuery::create()->exists()
            && !DepositQuery::create()->exists()
            && !PledgeQuery::create()->exists();
    }

    /** @return array{families: int, people: int, givingRecords: int} */
    public static function getChurchInfoMoveCounts(): array
    {
        return [
            'families' => FamilyQuery::create()->count(),
            'people' => PersonQuery::create()->count(),
            'givingRecords' => PledgeQuery::create()->count(),
        ];
    }

    /**
     * Member sign-in needs working email. A new install turns it on the first time email starts working.
     * The demo import already turned it on, so with demo data it is only off because an administrator chose that.
     *
     * @return bool whether member sign-in was turned on
     */
    public static function turnOnMemberSignInWhenEmailStarts(bool $emailWorkedBefore): bool
    {
        if ($emailWorkedBefore || !SystemConfig::isEmailEnabled() || !self::isWindowOpen() || self::isDemoDataLoaded() || SystemConfig::getBooleanValue('bMemberSignIn')) {
            return false;
        }
        SystemConfig::setValue('bMemberSignIn', '1');

        return true;
    }
}
