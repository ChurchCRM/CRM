<?php

namespace ChurchCRM\model\ChurchCRM;

use ChurchCRM\model\ChurchCRM\Base\UserQuery as BaseUserQuery;
use Propel\Runtime\ActiveQuery\Criteria;

/**
 * Skeleton subclass for performing query and update operations on the 'user_usr' table.
 *
 *
 * You should add additional methods to this class to meet the
 * application requirements.  This class will only be generated as
 * long as it does not already exist in the output directory.
 */
class UserQuery extends BaseUserQuery
{
    /**
     * usr_Admin leaves the model at the 7.9.1 cutover, but the frozen
     * 7.8.6 volunteer script still calls this while the column exists.
     * Equality is the only comparison that script uses.
     *
     * @param string|bool|null $admin
     */
    public function filterByAdmin($admin = null, ?string $comparison = null)
    {
        if ($comparison !== null && $comparison !== Criteria::EQUAL) {
            throw new \LogicException('filterByAdmin only supports equality');
        }
        if (is_string($admin)) {
            $admin = in_array(strtolower($admin), ['false', 'off', '-', 'no', 'n', '0', ''], true) ? false : true;
        }

        return $this->where('user_usr.usr_Admin = ?', ($admin === null || $admin) ? 1 : 0, \PDO::PARAM_INT);
    }
}
