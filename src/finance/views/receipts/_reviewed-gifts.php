<?php

use ChurchCRM\Service\CanadianDonationReceiptService;
use ChurchCRM\Service\CanadianGiftReviewService;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\InputUtils;

$gifts = $giftReview['gifts'];
$showTotals = $gifts !== [] && $giftReview['problems'] === [];
$totals = CanadianGiftReviewService::totals($gifts);
$money = static fn (?int $cents): string => InputUtils::escapeHTML($cents === null ? gettext('Unknown') : CanadianDonationReceiptService::formatCents($cents));
?>
<?php if ($gifts !== []) : ?>
<table class="table table-sm table-stack-md-down mb-3" data-reviewed-gifts>
    <thead><tr>
        <th scope="col"><?= gettext('Gift Payments') ?></th>
        <th scope="col"><?= gettext('Date received') ?></th>
        <th scope="col"><?= gettext('Amount of gifts') ?></th>
        <th scope="col"><?= gettext('Advantage Description') ?></th>
        <th scope="col"><?= gettext('Amount of advantages') ?></th>
        <th scope="col"><?= gettext('Eligible Amount') ?></th>
    </tr></thead>
    <tbody>
    <?php foreach ($gifts as $gift) : ?>
    <tr>
        <td data-label="<?= InputUtils::escapeAttribute(gettext('Gift Payments')) ?>"><?= InputUtils::escapeHTML(implode(', ', array_keys($gift['source_cents']))) ?></td>
        <td data-label="<?= InputUtils::escapeAttribute(gettext('Date received')) ?>"><?= InputUtils::escapeHTML(DateTimeUtils::formatDate($gift['received_on'])) ?></td>
        <td data-label="<?= InputUtils::escapeAttribute(gettext('Amount of gifts')) ?>"><?= $money($gift['gross_cents']) ?></td>
        <td data-label="<?= InputUtils::escapeAttribute(gettext('Advantage Description')) ?>" class="text-break"><?= InputUtils::escapeHTML($gift['description']) ?></td>
        <td data-label="<?= InputUtils::escapeAttribute(gettext('Amount of advantages')) ?>"><?= $money($gift['advantage_cents']) ?></td>
        <td data-label="<?= InputUtils::escapeAttribute(gettext('Eligible Amount')) ?>"><?= $money($gift['eligible_cents']) ?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php if ($showTotals) : ?>
<dl class="d-flex flex-wrap gap-3 mb-3" data-gift-totals>
    <div><dt><?= gettext('Amount of gifts') ?></dt><dd class="mb-0"><?= $money($totals['gross_cents']) ?></dd></div>
    <div><dt><?= gettext('Amount of advantages') ?></dt><dd class="mb-0"><?= $money($totals['advantage_cents']) ?></dd></div>
    <div><dt><?= gettext('Eligible Amount') ?></dt><dd class="mb-0"><?= $money($totals['eligible_cents']) ?></dd></div>
</dl>
<?php endif; ?>
<?php endif; ?>
