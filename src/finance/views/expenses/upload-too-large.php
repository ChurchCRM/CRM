<?php

use ChurchCRM\Service\ExpenseReceiptService;
use ChurchCRM\Utils\InputUtils;

?>
<div class="alert alert-danger" role="alert"><?= InputUtils::escapeHTML(sprintf(gettext('File size exceeds the server limit of %s'), ExpenseReceiptService::maxSizeLabel())) ?></div>
