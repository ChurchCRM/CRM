<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\CanadianDonationReceiptService;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\InputUtils;

require SystemURLs::getDocumentRoot() . '/Include/Header.php';

$escape = InputUtils::escapeHTML(...);
$attr = InputUtils::escapeAttribute(...);
?>
<?php if ($error !== '') : ?>
<div class="alert alert-danger" role="alert"><?= $escape($error) ?></div>
<?php endif; ?>
<?php if ($saved) : ?>
<div class="alert alert-success" role="status" data-gift-review-saved><?= gettext('Gift review saved. Return to the receipt review and choose Check Again, or reload the replacement page.') ?></div>
<?php endif; ?>
<?php foreach ($giftReview['problems'] as $problem) : ?>
<div class="alert alert-warning" role="status"><?= $escape($problem) ?></div>
<?php endforeach; ?>
<p><?= gettext('ChurchCRM subtracts every recorded advantage, including small benefits. It does not apply the optional de minimis concession.') ?></p>
<?php if ($rows !== []) : ?>
<form method="post" action="<?= $attr($url) ?>" class="card mb-3" data-compact-gift-review>
    <div class="card-body">
        <?= CSRFUtils::getTokenInputField() ?>
        <input type="hidden" name="giftToken" value="<?= $attr($giftReview['token']) ?>">
        <?php if ($groups === []) : ?>
            <p><?= gettext('Use the same payment number for all fund allocations of one gift. Payment references are hints. Check the original gift records before grouping.') ?></p>
            <div class="row row-cols-1 row-cols-md-2 g-3 mb-3">
                <?php foreach ($rows as $id => $row) : ?>
                <div class="col"><div class="border rounded p-3 h-100" data-payment-id="<?= $id ?>">
                    <p class="mb-1"><a href="<?= $attr($row['url']) ?>" target="_blank" rel="noopener">#<?= $id ?></a> · <?= $escape($row['date']) ?> · <?= $escape($row['fund']) ?> · <?= $escape($row['amount']) ?></p>
                    <p class="small text-secondary text-break mb-2"><?= $escape($row['method']) ?> · <?= $escape($row['groupKey']) ?><?php if ($row['memo'] !== '') : ?> · <?= $escape($row['memo']) ?><?php endif; ?></p>
                    <?php if (trim($row['candidate'], '-0.') !== '') : ?>
                    <p class="small mb-2"><?= $escape(sprintf(gettext('Ledger non-deductible amount for review: %s'), $row['candidate'])) ?></p>
                    <?php endif; ?>
                    <label class="form-label" for="group-<?= $id ?>"><?= gettext('Gift Payment Number') ?></label>
                    <input type="number" min="1" required class="form-control" id="group-<?= $id ?>" name="groups[<?= $id ?>]" value="<?= $attr((string) filter_var($assignments[$id] ?? $id, FILTER_VALIDATE_INT)) ?>">
                </div></div>
                <?php endforeach; ?>
            </div>
            <button class="btn btn-primary" name="giftAction" value="organize"><?= gettext('Review Gift Groups') ?></button>
            <?php if ($giftReview['can_confirm_separate_zero'] && !array_any($rows, static fn (array $row): bool => trim($row['candidate'], '-0.') !== '')) : ?>
            <button class="btn btn-outline-secondary" name="giftAction" value="separate-zero" formnovalidate><?= gettext('Confirm Each Payment Is a Separate Gift With No Advantage') ?></button>
            <?php endif; ?>
        <?php else : ?>
            <?php foreach ($groups as $anchor => $payments) :
                $ids = array_keys($payments);
                sort($ids);
                $prior = $savedGifts[implode(',', $ids)] ?? [];
                $fields = (array) ($details[$anchor] ?? []);
                $state = $fields['state'] ?? ($prior === [] ? '' : match ($prior['advantage_cents']) { null => 'unknown', 0 => 'none', default => 'known' });
                $cents = $prior['advantage_cents'] ?? 0;
                $amount = $fields['amount'] ?? ($cents > 0 ? sprintf('%d.%02d', intdiv($cents, 100), $cents % 100) : '');
            ?>
            <fieldset class="border rounded p-3 mb-3" data-gift-group="<?= $anchor ?>">
                <legend class="float-none w-auto fs-4"><?= $escape(sprintf(gettext('Gift Payments: %s'), implode(', ', $ids))) ?></legend>
                <p><?= $escape($rows[$anchor]['date']) ?> · <?= $escape(CanadianDonationReceiptService::formatCents($grossByGroup[$anchor])) ?></p>
                <?php foreach ($ids as $id) : ?>
                <input type="hidden" name="groups[<?= $id ?>]" value="<?= $anchor ?>">
                <?php endforeach; ?>
                <label class="form-label" for="state-<?= $anchor ?>"><?= gettext('Advantage Status') ?></label>
                <select class="form-select mb-2" id="state-<?= $anchor ?>" name="details[<?= $anchor ?>][state]" required>
                    <option value=""><?= gettext('Select') ?></option>
                    <option value="none" <?= $state === 'none' ? 'selected' : '' ?>><?= gettext('Confirmed No Advantage') ?></option>
                    <option value="known" <?= $state === 'known' ? 'selected' : '' ?>><?= gettext('Known Nonzero Advantage') ?></option>
                    <option value="unknown" <?= $state === 'unknown' ? 'selected' : '' ?>><?= gettext('Unknown Advantage') ?></option>
                </select>
                <label class="form-label" for="amount-<?= $anchor ?>"><?= gettext('Advantage Amount (CAD)') ?></label>
                <input class="form-control mb-2" type="text" inputmode="decimal" maxlength="11" id="amount-<?= $anchor ?>" name="details[<?= $anchor ?>][amount]" value="<?= $attr(is_string($amount) ? $amount : '') ?>">
                <label class="form-label" for="description-<?= $anchor ?>"><?= gettext('Advantage Description') ?></label>
                <?php $description = $fields['description'] ?? $prior['description'] ?? ''; ?>
                <textarea class="form-control mb-2" maxlength="500" id="description-<?= $anchor ?>" name="details[<?= $anchor ?>][description]"><?= $escape(is_string($description) ? $description : '') ?></textarea>
                <label class="form-label" for="evidence-<?= $anchor ?>"><?= gettext('Evidence or Reference') ?></label>
                <?php $evidence = $fields['evidence'] ?? $prior['evidence'] ?? ''; ?>
                <textarea class="form-control" maxlength="500" id="evidence-<?= $anchor ?>" name="details[<?= $anchor ?>][evidence]"><?= $escape(is_string($evidence) ? $evidence : '') ?></textarea>
            </fieldset>
            <?php endforeach; ?>
            <button class="btn btn-primary" name="giftAction" value="save"><?= gettext('Save Gift Review') ?></button>
            <a class="btn btn-outline-secondary" href="<?= $attr($url) ?>"><?= gettext('Back') ?></a>
        <?php endif; ?>
    </div>
</form>
<?php else : ?>
<p><?= gettext('There are no payments in the selected calendar year.') ?></p>
<?php endif; ?>
<?php require __DIR__ . '/_reviewed-gifts.php'; ?>
<script src="<?= SystemURLs::assetVersioned('/skin/v2/finance-report-options.min.js') ?>" nonce="<?= SystemURLs::getCSPNonce() ?>"></script>
<?php require SystemURLs::getDocumentRoot() . '/Include/Footer.php'; ?>
