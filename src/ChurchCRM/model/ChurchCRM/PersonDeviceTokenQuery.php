<?php

/**
 * MIT License. This file is part of the Propel package.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace ChurchCRM\model\ChurchCRM;

use ChurchCRM\model\ChurchCRM\Base\PersonDeviceTokenQuery as BasePersonDeviceTokenQuery;

/**
 * Skeleton subclass for performing query and update operations on the 'person_device_token_pdt' table.
 *
 * Every token a remembered device replaced, by hash, so a replaced token used again is recognised. pdt_ReplacedAt is UTC, so the grace holds across a daylight-saving change
 *
 * You should add additional methods to this class to meet the
 * application requirements.  This class will only be generated as
 * long as it does not already exist in the output directory.
 *
 * @template ParentQuery extends \Propel\Runtime\ActiveQuery\TypedModelCriteria|null = null
 * @extends BasePersonDeviceTokenQuery<ParentQuery>
 */
class PersonDeviceTokenQuery extends BasePersonDeviceTokenQuery
{

}
