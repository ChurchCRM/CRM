<?php

namespace ChurchCRM\model\ChurchCRM;

use ChurchCRM\model\ChurchCRM\Base\TimelineEventQuery as BaseTimelineEventQuery;

/**
 * Skeleton subclass for performing query and update operations on the 'timeline_event' table.
 *
 * Append-only person and family timeline audit events, separated from user notes in note_nte
 *
 * You should add additional methods to this class to meet the
 * application requirements.  This class will only be generated as
 * long as it does not already exist in the output directory.
 *
 * @template ParentQuery extends \Propel\Runtime\ActiveQuery\TypedModelCriteria|null = null
 * @extends BaseTimelineEventQuery<ParentQuery>
 */
class TimelineEventQuery extends BaseTimelineEventQuery
{

}
