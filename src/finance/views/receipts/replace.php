<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\CanadianDonationReceiptService;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\InputUtils;

/**
 * @var \ChurchCRM\model\ChurchCRM\CanadianDonationReceipt $receipt the receipt being replaced
 * @var array $review the family's current gifts and address, as GivingStatementService::canadianReview() gives them; empty when it cannot be replaced
 * @var array $input the answers sent, when the form comes back with an error
 * @var string $error
 * @var string[] $problems what stops issuance for the year
 */

require SystemURLs::getDocumentRoot() . '/Include/Header.php';
$base = SystemURLs::getRootPath() . '/finance/receipts/' . $receipt->getId();
$id = (int) $receipt->getFamId();
$answer = static fn (string $key, string $default = ''): string => is_scalar($input[$key] ?? null) ? (string) $input[$key] : $default;
$perFamily = static fn (string $key, string $default = ''): string => is_array($input[$key] ?? null) && is_scalar($input[$key][$id] ?? null) ? (string) $input[$key][$id] : $default;
$checked = static fn (bool $on): string => $on ? 'checked' : '';
$blocked = $review === [] || $review['problems'] !== [] || $problems !== [];
$changed = $review !== [] && !in_array($perFamily('snapshot'), ['', $review['snapshot']], true);
?>

<?php if ($error !== '') : ?><div class="alert alert-danger" role="alert" id="replaceError"><?= InputUtils::escapeHTML($error) ?></div><?php endif; ?>
<?php if ($review === []) : ?>
<div class="alert alert-secondary" role="status"><?= gettext('Only an issued annual receipt whose family still exists can be replaced.') ?></div>
<?php else : ?>
<?php foreach (array_merge($problems, $review['problems']) as $problem) : ?>
<div class="alert alert-warning" role="status" data-replace-problem><?= InputUtils::escapeHTML($problem) ?></div>
<?php endforeach; ?>
<form method="post" action="<?= InputUtils::escapeAttribute($base . '/replace') ?>" id="replaceForm">
    <?= CSRFUtils::getTokenInputField('canadian_receipts') ?>
    <input type="hidden" name="idempotencyKey" value="<?= InputUtils::escapeAttribute($idempotencyKey) ?>">
    <input type="hidden" name="template" value="canadian">
    <input type="hidden" name="snapshot[<?= $id ?>]" value="<?= InputUtils::escapeAttribute($review['snapshot']) ?>">
    <div class="card mb-3"><div class="card-body">
        <p><?= InputUtils::escapeHTML(sprintf(gettext('The replacement covers every gift recorded for %1$d now: %2$s. Today\'s date, %3$s, is its issue date.'), (int) $receipt->getYear(), sprintf(ngettext('%1$d gift totaling %2$s', '%1$d gifts totaling %2$s', (int) $review['gifts']), (int) $review['gifts'], $review['total']), DateTimeUtils::formatDate(DateTimeUtils::getTodayDate()))) ?></p>
        <p class="text-secondary"><?= InputUtils::escapeHTML(sprintf(gettext('Receipt No. %1$s covered %2$s.'), $receipt->getSerial(), CanadianDonationReceiptService::amount($receipt, (int) $receipt->getGrossCents()))) ?></p>
        <?php if ($changed) : ?><div class="alert alert-warning" role="status" id="replaceGiftsChanged"><?= gettext('The gifts or mailing address changed since you last checked. Review them and confirm the donor again.') ?></div><?php endif; ?>
        <?php $giftListOpen = $changed; require __DIR__ . '/_gift-list.php'; ?>
            <?php $giftReview = $review['giftReview']; require __DIR__ . '/_reviewed-gifts.php'; ?>
            <?php if ($review['giftRows'] !== []) : ?>
            <p><a class="btn btn-outline-secondary" data-review-gifts href="<?= InputUtils::escapeAttribute(SystemURLs::getRootPath() . '/finance/reports/giving-statements/gifts/' . $id . '/' . (int) $receipt->getYear()) ?>" target="_blank" rel="noopener"><?= gettext('Review Gifts and Advantages') ?></a></p>
            <?php endif; ?>
        <p><?= nl2br(InputUtils::escapeHTML($review['address'])) ?></p>
        <label class="form-label" for="replaceReason"><?= gettext('Reason for the replacement') ?></label>
        <textarea class="form-control mb-3" id="replaceReason" name="reason" maxlength="400" rows="2" required><?= InputUtils::escapeHTML($answer('reason')) ?></textarea>
        <label class="form-label" for="donor-<?= $id ?>"><?= gettext('Verified Full Donor Name(s)') ?></label>
        <input class="form-control mb-2" id="donor-<?= $id ?>" name="donorNames[<?= $id ?>]" maxlength="300" value="<?= InputUtils::escapeAttribute($perFamily('donorNames', $receipt->getDonorName())) ?>">
        <label class="form-label" for="mixed-<?= $id ?>"><?= gettext('Do all selected-year gifts belong to the donor(s) named together above?') ?></label>
        <select class="form-select mb-2" id="mixed-<?= $id ?>" name="mixedDonors[<?= $id ?>]">
            <?php $mixed = $perFamily('mixedDonors'); ?>
            <option value=""><?= gettext('Select') ?></option><option value="no" <?= $mixed === 'no' ? 'selected' : '' ?>><?= gettext('Yes — one verified donor set') ?></option><option value="yes" <?= $mixed === 'yes' ? 'selected' : '' ?>><?= gettext('No — different donors; handle outside this feature') ?></option>
        </select>
        <label class="form-check mb-2"><input class="form-check-input" type="checkbox" name="donorVerified[<?= $id ?>]" value="1" <?= $checked(!$changed && $perFamily('donorVerified') === '1') ?>><span class="form-check-label"><?= gettext('These are the true donors for every gift in this family/calendar year, and the mailing address is correct.') ?></span></label>
        <?php foreach ([
            'signerAuthorized' => [
                'label' => gettext('The printed giving-statement signer is authorized to sign these receipts.'),
                'help' => gettext('Check that the person printed as the signer is someone your charity has authorized to sign official receipts, such as a director or treasurer.'),
            ],
            'monetaryOnly' => [
                'label' => gettext('Every included gift is a monetary gift received in Canadian dollars.'),
                'help' => gettext('An advantage is anything the donor got back for the gift, such as a dinner, an event ticket or merchandise.') . ' ' . gettext('Record each advantage in the gift review. Gifts of property, services and foreign currency require separate handling.'),
            ],
            'receivedDatesVerified' => [
                'label' => gettext('Payment dates reflect gift-received dates, including documented mailed-check postmark treatment.'),
                'help' => gettext('A gift belongs to the year it was received. A mailed check counts from its postmark date, so make sure checks postmarked in December and entered in January carry the postmark date.'),
            ],
        ] as $key => $attestation) :
            $helpId = $key . 'Help';
        ?>
        <div class="mb-2">
            <label class="form-check mb-0"><input class="form-check-input" type="checkbox" name="<?= InputUtils::escapeAttribute($key) ?>" value="1" aria-describedby="<?= InputUtils::escapeAttribute($helpId) ?>" required <?= $checked($answer($key) === '1' && !($changed && $key !== 'signerAuthorized')) ?>><span class="form-check-label"><?= InputUtils::escapeHTML($attestation['label']) ?></span></label>
            <div class="form-text ms-4" id="<?= InputUtils::escapeAttribute($helpId) ?>"><?= InputUtils::escapeHTML($attestation['help']) ?></div>
        </div>
        <?php endforeach; ?>
        <label class="form-check mb-3"><input class="form-check-input" type="checkbox" name="includeMemo" value="1" <?= $checked($answer('includeMemo') === '1' && !$changed) ?>><span class="form-check-label"><?= gettext('Include payment memos: I reviewed them as suitable for the donor.') ?></span></label>
        <div class="d-flex flex-wrap gap-2">
            <a class="btn btn-secondary" href="<?= InputUtils::escapeAttribute($base) ?>"><?= gettext('Back') ?></a>
            <button class="btn btn-primary" type="submit" id="issueReplacement" <?= $blocked ? 'disabled' : '' ?>><?= gettext('Issue Replacement') ?></button>
        </div>
    </div></div>
</form>
<?php endif; ?>

<?php require SystemURLs::getDocumentRoot() . '/Include/Footer.php'; ?>
