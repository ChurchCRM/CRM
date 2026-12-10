<?php

use ChurchCRM\Utils\InputUtils;

if (($flash ?? null) !== null) : ?>
<div class="alert alert-<?= InputUtils::escapeAttribute($flash['class']) ?>" role="alert" id="receiptFlash"><?= InputUtils::escapeHTML($flash['message']) ?></div>
<?php endif;
