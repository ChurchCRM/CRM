<?php

namespace ChurchCRM\model\ChurchCRM;

use ChurchCRM\model\ChurchCRM\Base\ExportJobQuery as BaseExportJobQuery;

/**
 * Skeleton subclass for performing query and update operations on the 'export_job_exj' table.
 *
 * A church-sized export running after the web request. The file is stored outside the web root under an unguessable name. Only the user who started the job may list, download, or delete it.
 *
 * You should add additional methods to this class to meet the
 * application requirements.  This class will only be generated as
 * long as it does not already exist in the output directory.
 *
 * @template ParentQuery extends \Propel\Runtime\ActiveQuery\TypedModelCriteria|null = null
 * @extends BaseExportJobQuery<ParentQuery>
 */
class ExportJobQuery extends BaseExportJobQuery
{

}
