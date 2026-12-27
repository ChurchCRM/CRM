<?php

use ChurchCRM\Utils\InputUtils;

?>
<div>
    <div class="text-secondary small"><?= sprintf(gettext('Step %1$d of %2$d'), (int) $importStep, (int) $importStepTotal) ?></div>
    <h3 class="card-title"><?php if ($importStepIcon !== ''): ?><i class="fa-solid <?= InputUtils::escapeAttribute($importStepIcon) ?> me-2"></i><?php endif; ?><?= $importStepTitle ?></h3>
</div>
