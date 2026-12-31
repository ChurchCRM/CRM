<?php

use ChurchCRM\Service\ExpenseReceiptService;
use ChurchCRM\Utils\InputUtils;

$receiptError = $errors['receipts'] ?? '';
$postLimit = ini_parse_quantity((string) ini_get('post_max_size'));
?>
<label class="form-label" for="expense-receipt-files"><?= gettext('Receipt') ?></label>
<input type="file" id="expense-receipt-files" name="receipts[]" multiple accept="image/jpeg,image/png,image/webp,application/pdf"
       class="form-control <?= $receiptError !== '' ? 'is-invalid' : '' ?>" aria-describedby="expense-receipts-help expense-receipts-problem"
       data-max-files="<?= (int) $receiptSlots ?>" data-max-bytes="<?= ExpenseReceiptService::maxBytes() ?>"
       data-max-total-bytes="<?= $postLimit > 0 ? (int) ($postLimit * 0.9) : 0 ?>" data-limit="<?= InputUtils::escapeAttribute(ExpenseReceiptService::maxSizeLabel()) ?>">
<div class="invalid-feedback d-block" id="expense-receipts-problem" role="alert"><?= InputUtils::escapeHTML($receiptError) ?></div>
<div class="form-text" id="expense-receipts-help">
    <?= InputUtils::escapeHTML(sprintf(gettext('Up to %1$d JPEG, PNG, WebP or PDF files, each up to %2$s.'), ExpenseReceiptService::MAX_FILES, ExpenseReceiptService::maxSizeLabel())) ?>
    <?php if ($errors !== [] && !isset($errors['reason'])): ?><?= gettext('Choose the files again.') ?><?php endif; ?>
</div>
