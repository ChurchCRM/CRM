<?php

namespace ChurchCRM\model\ChurchCRM;

use ChurchCRM\model\ChurchCRM\Base\Pledge as BasePledge;
use ChurchCRM\Service\FinancialService;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Exception\PropelException;
use Propel\Runtime\Map\TableMap;

/**
 * Skeleton subclass for representing a row from the 'pledge_plg' table.
 *
 *
 *
 * You should add additional methods to this class to meet the
 * application requirements.  This class will only be generated as
 * long as it does not already exist in the output directory.
 */
class Pledge extends BasePledge
{
    public const TYPE_PLEDGE = 'Pledge';
    public const TYPE_PAYMENT = 'Payment';

    /**
     * A gift of property. Its amount is the giver's estimate: the church's own reports count it,
     * bank totals and giving statements do not.
     */
    public const METHOD_GIFT_IN_KIND = 'NONCASH';

    /**
     * Whether the payment this row belongs to is flagged as a problem. A payment is one group key, and
     * one flagged fund row flags all of it; PledgeQuery::markPaymentFlagged() loads the group's flag.
     */
    public function isPaymentFlagged(): bool
    {
        return (bool) $this->getProblem()
            || ($this->hasVirtualColumn(PledgeQuery::PAYMENT_FLAGGED) && (bool) $this->getVirtualColumn(PledgeQuery::PAYMENT_FLAGGED));
    }

    public function isGiftInKind(): bool
    {
        return $this->getMethod() === self::METHOD_GIFT_IN_KIND;
    }

    public function getFormattedFY(): string
    {
        return FinancialService::formatFiscalYear($this->getFyId());
    }

    /**
     * Code to be run before deleting the object in database.
     */
    public function preDelete(?ConnectionInterface $con = null): bool
    {
        $deposit = $this->getDepId() ? DepositQuery::create()->findOneById($this->getDepId(), $con) : null;
        if ($deposit !== null && $deposit->getClosed()) {
            throw new PropelException('Cannot delete a payment from a closed deposit', 500);
        }

        return parent::preDelete($con);
    }

    public function toArray(string $keyType = TableMap::TYPE_PHPNAME, bool $includeLazyLoadColumns = true, array $alreadyDumpedObjects = [], bool $includeForeignObjects = false): array
    {
        $array = parent::toArray($keyType, $includeLazyLoadColumns, $alreadyDumpedObjects, $includeForeignObjects);
        
        // Only add FamilyString if foreign objects are NOT included
        // When $includeForeignObjects is true, the Family object is already serialized in the array
        // and attempting to access it again can cause circular reference issues
        if (!$includeForeignObjects) {
            $family = $this->getFamily();

            if ($family) {
                // This must be done in the Pledge object model instead of during a query with Propel's ->WithColumn() syntax
                // because the getFamilyString logic is implemented in PHP, not SQL, and the consumer of this object
                // expects to see the fully-formatted family string (name, address, state) instead of only family name.
                // i.e. commit 33b40c973685b7f03cfb3e79241fe53594b83f04 does it incorrectly.
                $array['FamilyString'] = $family->getFamilyString();
            } else {
                // Ensure FamilyString is always present for DataTables compatibility
                $array['FamilyString'] = null;
            }
        }

        return $array;
    }
}
