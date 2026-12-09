<?php

namespace ChurchCRM\model\ChurchCRM;

use ChurchCRM\model\ChurchCRM\Base\UserSetting as BaseUserSetting;

/**
 * Skeleton subclass for representing a row from the 'user_settings' table.
 *
 *
 *
 * You should add additional methods to this class to meet the
 * application requirements.  This class will only be generated as
 * long as it does not already exist in the output directory.
 */
class UserSetting extends BaseUserSetting
{
    public const UI_STYLE = 'ui.style';
    public const UI_LOCALE = 'ui.locale';
    public const UI_BOXED = 'ui.boxed';
    public const UI_SIDEBAR = 'ui.sidebar';
    public const UI_SIDEBAR_FOLDED = 'ui.sidebar.folded';
    public const UI_THEME_PRIMARY = 'ui.theme.primary';

    public const FINANCE_SHOW_PAYMENTS = 'finance.show.payments';
    public const FINANCE_SHOW_PLEDGES = 'finance.show.pledges';
    public const FINANCE_SHOW_SINCE = 'finance.show.since';

    /** Comma-separated keys of the roster columns this user hid on Sunday School class pages. */
    public const SUNDAYSCHOOL_CLASS_HIDDEN_COLUMNS = 'ui.sundayschool.class.hidden';

    /** Roster columns a user may hide on a Sunday School class page, in table order. */
    public const SUNDAYSCHOOL_CLASS_COLUMNS = ['grade', 'age', 'mobile', 'email', 'father', 'mother'];

    /** Attendance-sheet dates this user last printed, ISO Y-m-d. No-school days append 1 to 8 to their key. */
    public const SUNDAYSCHOOL_ATTENDANCE_FIRST_SUNDAY = 'sundayschool.attendance.firstSunday';
    public const SUNDAYSCHOOL_ATTENDANCE_LAST_SUNDAY = 'sundayschool.attendance.lastSunday';
    public const SUNDAYSCHOOL_ATTENDANCE_NO_SCHOOL = 'sundayschool.attendance.noSchool';
    public const SUNDAYSCHOOL_ATTENDANCE_MIN_YEAR = 1000;

    public function set(User $user, $name, $value): void
    {
        $this->setUser($user);
        $this->setName($name);
        $this->setValue($value);
    }
}
