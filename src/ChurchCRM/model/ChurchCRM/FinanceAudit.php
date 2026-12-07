<?php

/**
 * MIT License. This file is part of the Propel package.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChurchCRM\model\ChurchCRM;

use ChurchCRM\model\ChurchCRM\Base\FinanceAudit as BaseFinanceAudit;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Exception\PropelException;

/**
 * Skeleton subclass for representing a row from the 'finance_audit_faud' table.
 *
 * Append-only history of finance changes: each pledge or payment group created, edited, deleted or re-credited, with the row values before and after. Written by FinanceAuditService; nothing updates or deletes a row.
 *
 * You should add additional methods to this class to meet the
 * application requirements.  This class will only be generated as
 * long as it does not already exist in the output directory.
 */
class FinanceAudit extends BaseFinanceAudit
{
    public function preUpdate(?ConnectionInterface $con = null): bool
    {
        throw new PropelException('The finance audit log is append-only');
    }

    public function preDelete(?ConnectionInterface $con = null): bool
    {
        throw new PropelException('The finance audit log is append-only');
    }
}
