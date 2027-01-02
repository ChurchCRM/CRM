<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\CurrencyFormatter;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\InputUtils;

require SystemURLs::getDocumentRoot() . '/Include/Header.php';
require __DIR__ . '/../_charity-details-banner.php';

$selected = static fn (string $key): array => array_map(strval(...), (array) ($query[$key] ?? []));
$selectedFamilies = array_map(strval(...), $criteria['familyIds']);
$selectedPersonId = (int) ($criteria['personId'] ?? 0);
$selectedClasses = $selected('classList');
$selectedFunds = $selected('funds');
$byDeposit = $criteria['byDepositDate'];
$base = SystemURLs::getRootPath() . '/finance/reports/giving-statements';
?>

<?php if ($canadianEnabled) : ?>
<nav class="d-flex gap-2 mb-3" aria-label="<?= InputUtils::escapeAttribute(gettext('Statement Template')) ?>">
    <a class="btn btn-outline-primary" href="<?= InputUtils::escapeAttribute($base) ?>"><?= gettext('Standard Giving Statement') ?></a>
    <a class="btn btn-outline-primary" href="<?= InputUtils::escapeAttribute($base . '?template=canadian') ?>"><?= gettext('Canadian Official Receipt') ?></a>
</nav>
<?php endif; ?>
<?php if ($canadianError !== '') : ?><div class="alert alert-danger" role="alert" id="canadianError"><?= InputUtils::escapeHTML($canadianError) ?></div><?php endif; ?>
<?php if ($canadian) : ?>
<div class="alert alert-info" role="note"><?= gettext('Issued receipts go into the receipt register. Each keeps its number and its original PDF, and a later download returns that same file.') ?> <?= gettext('To correct a receipt, replace it from the register: the replacement gets a new number and the original is cancelled and kept.') ?> <?= gettext('A signature image is not a secure digital signature.') ?> <a href="<?= InputUtils::escapeAttribute(SystemURLs::getRootPath() . '/finance/receipts') ?>"><?= gettext('Open the Receipt Register') ?></a></div>
<p><?= gettext('Mixed-donor family payment sets cannot be split here; handle them outside this feature.') ?></p>
<?php
$answer = static fn (string $key, string $default = ''): string => is_scalar($query[$key] ?? null) ? (string) $query[$key] : $default;
// A new page starts blank: answers given for other families never carry over.
$kept = static fn (string $key): string => $canadianFresh ? '' : $answer($key);
$perFamily = static fn (string $key, int $id): string => !$canadianFresh && is_array($query[$key] ?? null) && is_scalar($query[$key][$id] ?? null) ? (string) $query[$key][$id] : '';
$checked = static fn (bool $on): string => $on ? 'checked' : '';
$included = array_map(strval(...), (array) ($query['family'] ?? []));
$chosen = array_map(strval(...), $canadianPage !== null ? $canadianPage['selection'] : (array) ($query['family'] ?? []));
?>
<form method="post" action="<?= InputUtils::escapeAttribute($base . '?template=canadian') ?>" id="canadianReportForm">
    <?= CSRFUtils::getTokenInputField() ?>
    <input type="hidden" name="template" value="canadian">
    <?php if ($canadianReview !== []) : ?>
    <input type="hidden" name="calendarYear" value="<?= (int) $query['calendarYear'] ?>">
    <input type="hidden" name="selection" value="<?= InputUtils::escapeAttribute(implode(',', $canadianPage['selection'])) ?>">
    <input type="hidden" name="page" value="<?= (int) $canadianPage['page'] ?>">
    <input type="hidden" name="pageSize" value="<?= (int) $canadianPage['size'] ?>">
    <input type="hidden" name="reviewed" value="<?= InputUtils::escapeAttribute(implode(',', array_column($canadianReview, 'id'))) ?>">
    <p><a href="<?= InputUtils::escapeAttribute($base . '?template=canadian') ?>"><?= gettext('Change Selection') ?></a></p>
    <?php endif; ?>
    <div class="card mb-3"><div class="card-body">
        <label class="form-label" for="calendarYear"><?= gettext('Gift Calendar Year') ?></label>
        <input class="form-control mb-3" type="number" id="calendarYear" <?= $canadianReview !== [] ? 'disabled' : 'name="calendarYear"' ?> min="1991" max="<?= (int) DateTimeUtils::getToday()->format('Y') ?>" value="<?= InputUtils::escapeAttribute($answer('calendarYear', (string) ((int) DateTimeUtils::getToday()->format('Y') - 1))) ?>" required>
        <label class="form-label" for="canadianFamily"><?= gettext('Filter by Family') ?></label>
        <select class="form-select mb-3" <?= $canadianReview !== [] ? 'disabled' : 'name="family[]" data-compact-selection' ?> id="canadianFamily" multiple size="8" required>
            <?php foreach ($families as $family) : ?>
            <option value="<?= (int) $family['id'] ?>" <?= in_array((string) $family['id'], $chosen, true) ? 'selected' : '' ?>><?= InputUtils::escapeHTML($family['label']) ?></option>
            <?php endforeach; ?>
        </select>
        <button class="btn btn-primary" type="submit" name="review" value="1" formnovalidate id="canadianReview"><?= $canadianReview !== [] ? gettext('Check Again') : gettext('Review Selected Families') ?></button>
        <a class="btn btn-outline-secondary" target="_blank" rel="noopener" href="<?= InputUtils::escapeAttribute($base . '/sample?template=canadian') ?>"><?= gettext('Preview PDF') ?></a>
    </div></div>
    <?php if ($canadianReview !== []) : ?>
    <?php
    $blocked = array_filter($canadianReview, static fn (array $review): bool => $review['problems'] !== [] && $review['issued'] === null);
    $open = array_filter($canadianReview, static fn (array $review): bool => $review['problems'] === []);
    $giftsChanged = array_filter($canadianReview, static fn (array $review): bool => $review['issued'] === null && !in_array($perFamily('snapshot', (int) $review['id']), ['', $review['snapshot']], true)) !== [];
    ?>
    <?php if ($blocked !== []) : ?>
    <div class="alert alert-warning" role="status" id="canadianBlocked"><?= InputUtils::escapeHTML(sprintf(ngettext('%d family cannot get a receipt yet and is left out. Fix the problem listed under it, then choose Check Again.', '%d families cannot get a receipt yet and are left out. Fix the problems listed under them, then choose Check Again.', count($blocked)), count($blocked))) ?></div>
    <?php endif; ?>
    <div class="card mb-3"><div class="card-body">
        <p class="mb-3"><?= InputUtils::escapeHTML(sprintf(gettext('Receipts issued now are dated %s.'), DateTimeUtils::formatDate(DateTimeUtils::getTodayDate()))) ?></p>
        <?php if ($canadianPage['pages'] > 1) : ?>
        <div class="d-flex flex-wrap align-items-center gap-2 mb-2" id="canadianPages">
            <span class="fw-semibold me-auto" id="canadianPageLabel"><?= InputUtils::escapeHTML(sprintf(gettext('Page %1$s of %2$s'), $canadianPage['page'], $canadianPage['pages'])) ?></span>
            <button class="btn btn-sm btn-outline-secondary" type="submit" name="toPage" value="<?= (int) $canadianPage['page'] - 1 ?>" formnovalidate id="canadianPreviousPage" <?= $canadianPage['page'] > 1 ? '' : 'disabled' ?>><?= gettext('Previous') ?></button>
            <button class="btn btn-sm btn-outline-secondary" type="submit" name="toPage" value="<?= (int) $canadianPage['page'] + 1 ?>" formnovalidate id="canadianNextPage" <?= $canadianPage['page'] < $canadianPage['pages'] ? '' : 'disabled' ?>><?= gettext('Next') ?></button>
        </div>
        <p class="form-text mb-3"><?= InputUtils::escapeHTML(sprintf(gettext('Families are reviewed and issued %d per page. Issue this page before you change pages: answers on this page are not kept.'), $canadianPage['size'])) ?></p>
        <?php endif; ?>
        <?php foreach ($canadianReview as $review) : ?>
        <?php if ($review['issued'] !== null) : ?>
        <fieldset class="border rounded p-3 mb-3" data-family-id="<?= (int) $review['id'] ?>" data-issued="1">
            <legend class="float-none w-auto fs-4"><?= InputUtils::escapeHTML($review['name']) ?></legend>
            <input type="hidden" name="snapshot[<?= (int) $review['id'] ?>]" value="<?= InputUtils::escapeAttribute($review['snapshot']) ?>">
            <p class="text-success mb-0"><i class="fa-solid fa-circle-check me-1"></i><a href="<?= InputUtils::escapeAttribute(SystemURLs::getRootPath() . '/finance/receipts/' . $review['issued']['id']) ?>"><?= InputUtils::escapeHTML(sprintf(gettext('Receipt No. %s issued.'), $review['issued']['serial'])) ?></a></p>
            <?php if ($review['issued']['grossCents'] !== $review['cents']) : ?>
            <p class="text-warning mt-2 mb-0" data-gifts-changed="1"><i class="fa-solid fa-triangle-exclamation me-1"></i><?= InputUtils::escapeHTML(sprintf(gettext('Gifts now total %1$s, but receipt No. %2$s covers %3$s. To add or correct gifts, replace that receipt from the receipt register.'), $review['total'], $review['issued']['serial'], CurrencyFormatter::format($review['issued']['grossCents'] / 100))) ?></p>
            <?php endif; ?>
        </fieldset>
        <?php continue; ?>
        <?php endif; ?>
        <?php $id = (int) $review['id']; $changed = $perFamily('snapshot', $id) !== '' && $perFamily('snapshot', $id) !== $review['snapshot']; $ok = $review['problems'] === []; $include = $ok && ($canadianFresh || in_array((string) $id, $included, true)); ?>
        <fieldset class="border rounded p-3 mb-3" data-family-id="<?= $id ?>">
            <legend class="float-none w-auto fs-4"><?= InputUtils::escapeHTML($review['name']) ?><?php if ($review['inactive']) : ?> <span class="badge bg-secondary-lt text-secondary fs-6"><?= gettext('Inactive') ?></span><?php endif; ?></legend>
            <input type="hidden" name="snapshot[<?= $id ?>]" value="<?= InputUtils::escapeAttribute($review['snapshot']) ?>">
            <?php if ($changed) : ?><div class="alert alert-warning" role="status"><?= gettext('The gifts or mailing address changed since you last checked. Review them and confirm the donor again.') ?></div><?php endif; ?>
            <p><?= nl2br(InputUtils::escapeHTML($review['address'])) ?></p>
            <?php $giftListOpen = $changed; require __DIR__ . '/../receipts/_gift-list.php'; ?>
            <?php $giftReview = $review['giftReview']; require __DIR__ . '/../receipts/_reviewed-gifts.php'; ?>
            <?php if ($review['giftRows'] !== []) : ?>
            <p><a class="btn btn-outline-secondary" data-review-gifts href="<?= InputUtils::escapeAttribute(SystemURLs::getRootPath() . '/finance/reports/giving-statements/gifts/' . $id . '/' . (int) $query['calendarYear']) ?>" target="_blank" rel="noopener"><?= gettext('Review Gifts and Advantages') ?></a></p>
            <?php endif; ?>
            <?php if (!$ok) : ?>
            <div class="alert alert-danger" role="alert">
                <strong><?= gettext('No receipt can be generated for this family yet') ?>:</strong>
                <ul class="mb-0"><?php foreach ($review['problems'] as $problem) : ?><li><?= InputUtils::escapeHTML($problem) ?></li><?php endforeach; ?></ul>
            </div>
            <?php endif; ?>
            <label class="form-check mb-2"><input class="form-check-input" type="checkbox" name="family[]" value="<?= $id ?>" <?= $checked($include) ?> <?= $ok ? '' : 'disabled' ?>><span class="form-check-label"><?= gettext('Include this family in the download') ?></span></label>
            <label class="form-label" for="donor-<?= $id ?>"><?= gettext('Verified Full Donor Name(s)') ?></label>
            <input class="form-control mb-1" id="donor-<?= $id ?>" name="donorNames[<?= $id ?>]" maxlength="300" value="<?= InputUtils::escapeAttribute($canadianFresh ? $review['suggestedName'] : $perFamily('donorNames', $id)) ?>">
            <div class="form-text mb-2"><?= gettext('Filled in from the heads of household and spouses. Edit it to match the donors exactly.') ?></div>
            <label class="form-label" for="mixed-<?= $id ?>"><?= gettext('Do all selected-year gifts belong to the donor(s) named together above?') ?></label>
            <select class="form-select mb-2" id="mixed-<?= $id ?>" name="mixedDonors[<?= $id ?>]">
                <?php $mixed = $perFamily('mixedDonors', $id); ?>
                <option value=""><?= gettext('Select') ?></option><option value="no" <?= $mixed === 'no' ? 'selected' : '' ?>><?= gettext('Yes — one verified donor set') ?></option><option value="yes" <?= $mixed === 'yes' ? 'selected' : '' ?>><?= gettext('No — different donors; handle outside this feature') ?></option>
            </select>
            <label class="form-check"><input class="form-check-input" type="checkbox" name="donorVerified[<?= $id ?>]" value="1" <?= $checked(!$changed && $perFamily('donorVerified', $id) === '1') ?>><span class="form-check-label"><?= gettext('These are the true donors for every gift in this family/calendar year, and the mailing address is correct.') ?></span></label>
        </fieldset>
        <?php endforeach; ?>
        <?php foreach ([
            'signerAuthorized' => [
                gettext('The printed giving-statement signer is authorized to sign these receipts.'),
                gettext('Check that the person printed as the signer is someone your charity has authorized to sign official receipts, such as a director or treasurer.'),
            ],
            'monetaryOnly' => [
                gettext('Every included gift is a monetary gift received in Canadian dollars.'),
                gettext('An advantage is anything the donor got back for the gift, such as a dinner, an event ticket or merchandise.') . ' ' . gettext('Record each advantage in the gift review. Gifts of property, services and foreign currency require separate handling.'),
            ],
            'receivedDatesVerified' => [
                gettext('Payment dates reflect gift-received dates, including documented mailed-check postmark treatment.'),
                gettext('A gift belongs to the year it was received. A mailed check counts from its postmark date, so make sure checks postmarked in December and entered in January carry the postmark date.'),
            ],
        ] as $key => [$label, $help]) : ?>
        <div class="mb-2">
            <label class="form-check mb-0"><input class="form-check-input" type="checkbox" name="<?= InputUtils::escapeAttribute($key) ?>" value="1" required aria-describedby="<?= InputUtils::escapeAttribute($key) ?>Help" <?= $checked($kept($key) === '1' && !($giftsChanged && $key !== 'signerAuthorized')) ?>><span class="form-check-label"><?= InputUtils::escapeHTML($label) ?></span></label>
            <div class="form-text ms-4" id="<?= InputUtils::escapeAttribute($key) ?>Help"><?= InputUtils::escapeHTML($help) ?></div>
        </div>
        <?php endforeach; ?>
        <label class="form-check mb-2"><input class="form-check-input" type="checkbox" name="includeMemo" value="1" <?= $checked($kept('includeMemo') === '1' && !$giftsChanged) ?>><span class="form-check-label"><?= gettext('Include payment memos: I reviewed them as suitable for the donor.') ?></span></label>
        <input type="hidden" name="idempotencyKey" value="<?= InputUtils::escapeAttribute($idempotencyKey) ?>">
        <?php if ($canadianIssueProblems !== []) : ?>
        <div class="alert alert-warning" role="status" id="canadianIssueBlocked">
            <strong><?= gettext('Receipts cannot be issued yet') ?>:</strong>
            <ul class="mb-0"><?php foreach ($canadianIssueProblems as $problem) : ?><li><?= InputUtils::escapeHTML($problem) ?></li><?php endforeach; ?></ul>
        </div>
        <?php endif; ?>
        <div class="d-flex flex-wrap gap-2">
            <button class="btn btn-outline-secondary" type="submit" formaction="<?= InputUtils::escapeAttribute($base . '/download') ?>" formtarget="_blank" id="canadianDownload" <?= $open === [] ? 'disabled' : '' ?>><i class="fa-solid fa-eye me-1"></i><?= gettext('Preview Draft PDF') ?></button>
            <button class="btn btn-primary" type="submit" formaction="<?= InputUtils::escapeAttribute($base . '/issue') ?>" id="canadianIssue" <?= $open === [] || $canadianIssueProblems !== [] ? 'disabled' : '' ?>><i class="fa-solid fa-stamp me-1"></i><?= gettext('Issue Receipts') ?></button>
        </div>
    </div></div>
    <?php endif; ?>
</form>
<?php else : ?>

<?php if ($statementsBlocked) : ?>
<div class="alert alert-danger" role="alert" id="churchNameMissing"><?= gettext('Statements cannot be generated until the church name is filled in on Church Information.') ?></div>
<?php endif; ?>
<?php if ($undepositedWarning !== '') : ?>
<div class="alert alert-warning" role="alert" id="undepositedWarning">
    <i class="fa-solid fa-triangle-exclamation me-1"></i>
    <strong><?= gettext('Undeposited payments left out') ?></strong>
    <?= InputUtils::escapeHTML($undepositedWarning) ?>
    <a href="<?= InputUtils::escapeAttribute(SystemURLs::getRootPath() . '/finance/deposit/search') ?>"><?= gettext('Review') ?></a>
</div>
<?php endif; ?>
<?php if ($summary !== null && $summary['gifts'] === 0 && ($summary['anonymous']['allocations'] ?? 0) === 0) : ?>
<div class="alert alert-warning" role="alert">
    <i class="fa-solid fa-triangle-exclamation me-1"></i>
    <strong><?= gettext('No Data Found') ?></strong>
    <?= gettext('No records were returned from the previous report. Please adjust your filters or date range and try again.') ?>
</div>
<?php elseif ($summary !== null) : ?>
<div class="card mb-3" id="givingPreview">
    <div class="card-body">
        <?php $previewCombined = $criteria['personId'] > 0 && $criteria['familyIds'] !== []; ?>
        <div class="alert <?= $previewCombined ? 'alert-warning' : 'alert-info' ?> mb-3" role="status" id="previewScope"><?= InputUtils::escapeHTML($scopeDescription) ?></div>
        <div class="row g-3 align-items-center">
            <div class="col-6 col-md-2">
                <div class="text-secondary"><?= gettext('Giving Statements') ?></div>
                <div class="h2 mb-0" id="previewStatements"><?= (int) $summary['statements'] ?></div>
                <?php if ($summary['inactive'] > 0) : ?><span class="badge bg-secondary-lt text-secondary mt-1" id="previewInactive"><?= gettext('Inactive') ?> <?= (int) $summary['inactive'] ?></span><?php endif; ?>
            </div>
            <div class="col-6 col-md-2">
                <div class="text-secondary"><?= gettext('Gifts') ?></div>
                <div class="h2 mb-0" id="previewGifts"><?= (int) $summary['gifts'] ?></div>
                <div class="small text-secondary"><span id="previewAllocations"><?= (int) $summary['allocations'] ?></span> <?= gettext('Allocations') ?></div>
            </div>
            <div class="col-12 col-md-4">
                <div class="text-secondary"><?= gettext('PDF / Email Total') ?></div>
                <div class="h2 mb-0" id="previewTotal"><?= InputUtils::escapeHTML($summary['total']) ?></div>
                <?php if (($summary['giftsInKind']['gifts'] ?? 0) > 0) : ?>
                <div class="small text-secondary" id="previewGiftsInKind">
                    <?= InputUtils::escapeHTML(sprintf(ngettext('%1$d gift in kind, valued at %2$s by its giver, is listed without a value and not in the total.', '%1$d gifts in kind, valued at %2$s by their givers, are listed without a value and not in the total.', (int) $summary['giftsInKind']['gifts']), (int) $summary['giftsInKind']['gifts'], $summary['giftsInKind']['estimate'])) ?>
                </div>
                <?php endif; ?>
                <?php if (($summary['anonymous']['allocations'] ?? 0) > 0 || ($summary['giftsInKind']['gifts'] ?? 0) > 0) : ?>
                <div class="small text-secondary" id="previewCsvReconcile">
                    <?= sprintf(gettext('CSV Total: %s (%d gifts, %d allocations)'), InputUtils::escapeHTML($summary['csvTotal']), (int) $summary['csvGifts'], (int) $summary['csvAllocations']) ?>
                </div>
                <?php endif; ?>
            </div>
            <div class="col-12 col-md-4 d-flex flex-wrap gap-2 justify-content-md-end">
                <?php if (!$statementsBlocked && $summary['statements'] > 0) : ?>
                <a class="btn btn-primary" id="downloadPdf" target="_blank" rel="noopener" href="<?= InputUtils::escapeAttribute($base . '/download?output=pdf&' . $downloadQuery) ?>">
                    <i class="fa-solid fa-file-pdf me-1"></i><?= gettext('Download PDF') ?>
                </a>
                <?php endif; ?>
                <a class="btn btn-outline-secondary" id="downloadCsv" href="<?= InputUtils::escapeAttribute($base . '/download?output=csv&' . $downloadQuery) ?>">
                    <i class="fa-solid fa-file-csv me-1"></i><?= gettext('Download CSV') ?>
                </a>
            </div>
        </div>
        <?php if (($summary['anonymous']['allocations'] ?? 0) > 0) : ?>
        <div class="alert alert-info mt-3 mb-0" role="status" id="previewAnonymous">
            <strong><?= gettext('Anonymous gifts (excluded from PDF and email, included in CSV):') ?></strong>
            <?= sprintf(gettext('%s (%d gifts, %d allocations)'), InputUtils::escapeHTML($summary['anonymous']['total']), (int) $summary['anonymous']['gifts'], (int) $summary['anonymous']['allocations']) ?>
        </div>
        <?php endif; ?>
        <?php if (!empty($summary['recipients'])) : ?>
        <div class="table-responsive mt-3" id="previewRecipients">
            <table class="table table-sm table-vcenter mb-0">
                <thead>
                    <tr>
                        <th><?= gettext('Recipient') ?></th>
                        <th class="text-end"><?= gettext('Gifts') ?></th>
                        <th class="text-end"><?= gettext('Allocations') ?></th>
                        <th class="text-end"><?= gettext('Total') ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($summary['recipients'] as $recipient) : ?>
                    <tr>
                        <td><?= InputUtils::escapeHTML($recipient['name']) ?><?php if ($recipient['inactive']) : ?> <span class="badge bg-secondary-lt text-secondary ms-1"><?= gettext('Inactive') ?></span><?php endif; ?><?php if ($recipient['deceased']) : ?> <span class="badge bg-secondary-lt text-secondary ms-1"><?= gettext('Deceased') ?></span><?php endif; ?></td>
                        <td class="text-end"><?= (int) $recipient['gifts'] ?></td>
                        <td class="text-end"><?= (int) $recipient['allocations'] ?></td>
                        <td class="text-end"><?= InputUtils::escapeHTML($recipient['total']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>
<?php if (array_filter($paymentsToConfirm, static fn (array $list): bool => $list['count'] > 0) !== []) : ?>
<div class="card mb-3" id="paymentsToConfirm">
    <div class="card-header"><h3 class="card-title"><i class="fa-solid fa-clipboard-check me-2"></i><?= gettext('Payments to Confirm') ?></h3></div>
    <?php
    $toConfirm = $paymentsToConfirm;
    $confirmPrefix = 'confirm';
    require __DIR__ . '/_payments-to-confirm.php';
    ?>
</div>
<?php endif; ?>

<?php
$presetReport = 'giving-statements';
$presetForm = 'givingReportForm';
require SystemURLs::getDocumentRoot() . '/Include/ReportPresets.php';
?>

<form method="get" action="<?= InputUtils::escapeAttribute($base) ?>" id="givingReportForm" data-preview-url="<?= InputUtils::escapeAttribute($base . '/preview') ?>">
    <input type="hidden" name="preview" value="1">
    <?php $narrowOpen = $summary === null || $summary['gifts'] === 0; ?>
    <?php if (!$narrowOpen) : ?>
    <p><button class="btn btn-outline-secondary" type="button" data-bs-toggle="collapse" data-bs-target="#narrowList" aria-expanded="false" aria-controls="narrowList" id="narrowListToggle"><i class="fa-solid fa-sliders me-1"></i><?= gettext('Narrow the list') ?></button>
    <span class="text-body-secondary small ms-2"><?= InputUtils::escapeHTML(DateTimeUtils::formatDate($criteria['dateStart'])) ?> – <?= InputUtils::escapeHTML(DateTimeUtils::formatDate($criteria['dateEnd'])) ?></span></p>
    <?php endif; ?>
    <div id="narrowList" class="collapse <?= $narrowOpen ? 'show' : '' ?>">
    <div class="card mb-3">
        <div class="card-header"><h3 class="card-title"><?= gettext('Filters') ?></h3></div>
        <div class="card-body">
            <div class="row g-3 mb-3">
                <div class="col-md-4">
                    <label class="form-label" for="DateStart"><?= gettext('Report Start Date') ?></label>
                    <input type="text" class="form-control date-picker" name="DateStart" id="DateStart" maxlength="10" value="<?= InputUtils::escapeAttribute(DateTimeUtils::formatForDatePicker($criteria['dateStart'])) ?>">
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="DateEnd"><?= gettext('Report End Date') ?></label>
                    <input type="text" class="form-control date-picker" name="DateEnd" id="DateEnd" maxlength="10" value="<?= InputUtils::escapeAttribute(DateTimeUtils::formatForDatePicker($criteria['dateEnd'])) ?>">
                </div>
                <div class="col-md-4">
                    <label class="form-label"><?= gettext('Apply Report Dates To') ?></label>
                    <div class="d-flex gap-3">
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="datetype" value="Payment" id="datetypePayment" <?= $byDeposit ? '' : 'checked' ?>>
                            <label class="form-check-label" for="datetypePayment"><?= gettext('Payment Date') ?></label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="datetype" value="Deposit" id="datetypeDeposit" <?= $byDeposit ? 'checked' : '' ?>>
                            <label class="form-check-label" for="datetypeDeposit"><?= gettext('Deposit Date') ?></label>
                        </div>
                    </div>
                </div>
            </div>

            <div class="mb-3">
                <label class="form-label" for="deposit"><?= gettext('Filter by Deposit') ?></label>
                <select class="form-select" name="deposit" id="deposit">
                    <option value="0"><?= gettext('All deposits within date range') ?></option>
                    <?php foreach ($deposits as $deposit) : ?>
                        <option value="<?= (int) $deposit['id'] ?>" <?= $criteria['depositId'] === $deposit['id'] ? 'selected' : '' ?>><?= InputUtils::escapeHTML($deposit['label']) ?></option>
                    <?php endforeach; ?>
                </select>
                <div class="form-text"><?= gettext('If a deposit is selected, the date criteria are ignored.') ?></div>
            </div>

            <div class="mb-3">
                <label class="form-label" for="classList"><?= gettext('Classification') ?></label>
                <select name="classList[]" id="classList" class="form-select" multiple data-report-select>
                    <?php foreach ($classifications as $classification) : ?>
                        <option value="<?= (int) $classification['id'] ?>" <?= in_array((string) $classification['id'], $selectedClasses, true) ? 'selected' : '' ?>><?= InputUtils::escapeHTML($classification['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <div class="d-flex gap-2 mt-2">
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-select-all="classList"><?= gettext('Add All Classes') ?></button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-clear-all="classList"><?= gettext('Clear All Classes') ?></button>
                </div>
            </div>

            <div class="mb-3">
                <label class="form-label" for="family"><?= gettext('Filter by Family') ?></label>
                <select name="family[]" id="family" class="form-select" multiple data-report-select>
                    <?php foreach ($families as $family) : ?>
                        <option value="<?= (int) $family['id'] ?>" <?= in_array((string) $family['id'], $selectedFamilies, true) ? 'selected' : '' ?>><?= InputUtils::escapeHTML($family['label']) ?></option>
                    <?php endforeach; ?>
                </select>
                <div class="d-flex gap-2 mt-2">
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-select-all="family"><?= gettext('Add All Families') ?></button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-clear-all="family"><?= gettext('Clear All Families') ?></button>
                </div>
            </div>

            <div class="mb-3">
                <label class="form-label" for="personId"><?= gettext('Filter by Donor') ?></label>
                <select name="personId" id="personId" class="form-select" data-preset-default="0">
                    <option value="0"><?= gettext('All donors') ?></option>
                    <?php foreach ($people as $person) : ?>
                        <option value="<?= (int) $person['id'] ?>" <?= $selectedPersonId === $person['id'] ? 'selected' : '' ?>><?= InputUtils::escapeHTML($person['label']) ?></option>
                    <?php endforeach; ?>
                </select>
                <div class="form-text"><?= gettext('Includes all gifts credited to this donor across all families, matching their individual portal statement.') ?></div>
            </div>

            <div class="mb-3">
                <label class="form-label" for="fundsList"><?= gettext('Filter by Fund') ?></label>
                <select name="funds[]" id="fundsList" class="form-select" multiple data-report-select>
                    <?php $hasCategories = array_keys($fundGroups) !== ['']; ?>
                    <?php foreach ($fundGroups as $category => $funds) : ?>
                        <?php if ($hasCategories) : ?><optgroup label="<?= InputUtils::escapeAttribute($category !== '' ? $category : gettext('Uncategorized')) ?>"><?php endif; ?>
                        <?php foreach ($funds as $fund) : ?>
                            <option value="<?= (int) $fund['id'] ?>" <?= in_array((string) $fund['id'], $selectedFunds, true) ? 'selected' : '' ?>><?= InputUtils::escapeHTML($fund['name']) ?><?= $fund['inactive'] ? ' — ' . gettext('INACTIVE') : '' ?></option>
                        <?php endforeach; ?>
                        <?php if ($hasCategories) : ?></optgroup><?php endif; ?>
                    <?php endforeach; ?>
                </select>
                <div class="d-flex gap-2 mt-2">
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-select-all="fundsList"><?= gettext('Add All Funds') ?></button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-clear-all="fundsList"><?= gettext('Clear All Funds') ?></button>
                </div>
            </div>

            <div class="mb-0">
                <label class="form-label" for="minimum"><?= gettext('Minimum Total Amount') ?></label>
                <input class="form-control field-w-120" name="minimum" id="minimum" type="text" inputmode="decimal" value="<?= InputUtils::escapeAttribute($criteria['minimumCents'] > 0 ? (string) ($criteria['minimumCents'] / 100) : '0') ?>">
            </div>
        </div>
    </div>

    <div class="card mb-3">
        <div class="card-header"><h3 class="card-title"><?= gettext('Other Settings') ?></h3></div>
        <div class="card-body">
            <div class="mb-0">
                <label class="form-label"><?= gettext('Remittance Slip') ?></label>
                <div class="d-flex gap-3">
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="remittance" value="yes" id="remittanceYes" <?= $criteria['remittance'] ? 'checked' : '' ?>>
                        <label class="form-check-label" for="remittanceYes"><?= gettext('Yes') ?></label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="remittance" value="no" id="remittanceNo" <?= $criteria['remittance'] ? '' : 'checked' ?>>
                        <label class="form-check-label" for="remittanceNo"><?= gettext('No') ?></label>
                    </div>
                </div>
            </div>
        </div>
    </div>
    </div>

    <?php $formCombined = $criteria['personId'] > 0 && $criteria['familyIds'] !== []; ?>
    <div class="alert <?= $formCombined ? 'alert-warning' : 'alert-info' ?> mb-3" role="status" id="givingScopeNotice"
        data-scope-all="<?= InputUtils::escapeAttribute(gettext('Scope: All matching families and donors.')) ?>"
        data-scope-donor="<?= InputUtils::escapeAttribute(gettext('Scope: All gifts credited to the selected donor across all families (individual donor statement).')) ?>"
        data-scope-families="<?= InputUtils::escapeAttribute(gettext('Scope: Matching gifts in the selected families (household statements).')) ?>"
        data-scope-combined="<?= InputUtils::escapeAttribute(gettext("Scope: Selected donor's credited gifts plus all matching gifts in the selected families (combined OR filter).")) ?>"><?= InputUtils::escapeHTML($scopeDescription) ?></div>

    <div class="d-flex gap-2">
        <a class="btn btn-secondary" href="<?= InputUtils::escapeAttribute(SystemURLs::getRootPath() . '/finance/reports/year-end') ?>"><?= gettext('Back') ?></a>
        <button type="submit" class="btn btn-primary" id="previewReport"><i class="fa-solid fa-eye me-1"></i><?= gettext('Preview') ?></button>
    </div>
</form>

<div class="modal fade" id="givingPreviewModal" tabindex="-1" aria-labelledby="givingPreviewTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h3 class="modal-title" id="givingPreviewTitle"><?= gettext('Preview') ?></h3>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= InputUtils::escapeAttribute(gettext('Close')) ?>"></button>
            </div>
            <div class="modal-body">
                <div class="alert alert-info mb-3 d-none" role="status" id="modalScope"></div>
                <div class="row g-3" id="modalSummary">
                    <div class="col-12 col-sm-4">
                        <div class="text-secondary"><?= gettext('Giving Statements') ?></div>
                        <div class="h2 mb-0" id="modalStatements"></div>
                        <span class="badge bg-secondary-lt text-secondary mt-1 d-none" id="modalInactive"><?= gettext('Inactive') ?> <span id="modalInactiveCount"></span></span>
                    </div>
                    <div class="col-12 col-sm-4">
                        <div class="text-secondary"><?= gettext('Gifts') ?></div>
                        <div class="h2 mb-0" id="modalGifts"></div>
                        <div class="small text-secondary"><span id="modalAllocations"></span> <?= gettext('Allocations') ?></div>
                    </div>
                    <div class="col-12 col-sm-4">
                        <div class="text-secondary"><?= gettext('PDF / Email Total') ?></div>
                        <div class="h2 mb-0 text-break" id="modalTotal"></div>
                        <div class="small text-secondary d-none" id="modalCsvReconcile"></div>
                    </div>
                </div>
                <div class="alert alert-info mt-3 mb-0 d-none" id="modalAnonymous" role="status">
                    <strong><?= gettext('Anonymous gifts (excluded from PDF and email, included in CSV):') ?></strong>
                    <span id="modalAnonymousText"></span>
                </div>
                <div class="table-responsive mt-3 d-none" id="modalRecipientsWrap">
                    <table class="table table-sm table-vcenter mb-0">
                        <thead>
                            <tr>
                                <th><?= gettext('Recipient') ?></th>
                                <th class="text-end"><?= gettext('Gifts') ?></th>
                                <th class="text-end"><?= gettext('Allocations') ?></th>
                                <th class="text-end"><?= gettext('Total') ?></th>
                            </tr>
                        </thead>
                        <tbody id="modalRecipientsBody"></tbody>
                    </table>
                </div>
                <div class="alert alert-warning mt-3 mb-0 d-none" id="modalUndeposited" role="alert">
                    <strong><?= gettext('Undeposited payments left out') ?></strong>
                    <span id="modalUndepositedText"></span>
                </div>
                <div class="card my-3 d-none" id="modalConfirm"
                    data-label-date="<?= InputUtils::escapeAttribute(gettext('Date')) ?>"
                    data-label-method="<?= InputUtils::escapeAttribute(gettext('Method')) ?>"
                    data-label-fund="<?= InputUtils::escapeAttribute(gettext('Fund')) ?>"
                    data-label-amount="<?= InputUtils::escapeAttribute(gettext('Amount')) ?>"
                    data-label-review="<?= InputUtils::escapeAttribute(gettext('Review')) ?>"
                    data-label-undeposited="<?= InputUtils::escapeAttribute(gettext('See every payment not on a deposit')) ?>"
                    data-undeposited-url="<?= InputUtils::escapeAttribute(SystemURLs::getRootPath() . '/finance/payment/undeposited') ?>">
                    <div class="card-header"><h3 class="card-title"><i class="fa-solid fa-clipboard-check me-2"></i><?= gettext('Payments to Confirm') ?></h3></div>
                    <div class="list-group list-group-flush" id="modalConfirmList"></div>
                </div>
                <div class="alert alert-warning mb-0 d-none" id="modalEmpty" role="alert">
                    <strong><?= gettext('No Data Found') ?></strong>
                    <?= gettext('No records were returned from the previous report. Please adjust your filters or date range and try again.') ?>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= gettext('Close') ?></button>
                <form method="post" action="<?= InputUtils::escapeAttribute($base . '/download') ?>" id="modalDownload" class="d-flex gap-2 m-0">
                    <button type="submit" class="btn btn-outline-secondary" id="modalCsv" name="output" value="csv"><i class="fa-solid fa-file-csv me-1"></i><?= gettext('Download CSV') ?></button>
                    <?php if (!$statementsBlocked) : ?>
                    <button type="submit" class="btn btn-primary" id="modalPdf" name="output" value="pdf" formtarget="_blank"><i class="fa-solid fa-file-pdf me-1"></i><?= gettext('Download PDF') ?></button>
                    <?php endif; ?>
                </form>
            </div>
        </div>
    </div>
</div>

<?php endif; ?>
<script src="<?= SystemURLs::assetVersioned('/skin/v2/finance-report-options.min.js') ?>" nonce="<?= SystemURLs::getCSPNonce() ?>"></script>
<?php require SystemURLs::getDocumentRoot() . '/Include/Footer.php'; ?>
