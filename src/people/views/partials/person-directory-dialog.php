<?php

use ChurchCRM\Utils\InputUtils;

/*
 * The person page's Directory Listing dialog, opened from the Actions menu by staff with Edit
 * Records: whether the person is listed in the church directories and which details show.
 *
 * Variables: $directoryListing (listed, show, values, summary, selfOptOutDate, selfOptOutDateText,
 * csrfToken, familyId), $iPersonID. A detail with no value has no checkbox; its stored setting stays.
 * Behaviour: webpack/people/person-directory-listing.ts.
 */
if ($directoryListing['csrfToken'] === null) {
    return;
}
$directoryLabels = [
    'familyAddress' => gettext("Family's Addresses"),
    'familyHomePhone' => gettext("Family's Home Phone"),
    'address' => gettext('Address'),
    'homePhone' => gettext('Home Phone'),
    'cellPhone' => gettext('Cell'),
    'workPhone' => gettext('Work Phone'),
    'email' => gettext('Email'),
    'workEmail' => gettext('Work Email'),
    'birthday' => gettext('Birthday'),
    'wedding' => gettext('Wedding date'),
];
$directoryFieldsDisabled = $directoryListing['listed'] ? '' : ' disabled';
?>
<div class="modal fade" id="person-directory-modal" tabindex="-1" aria-labelledby="person-directory-modal-title" aria-hidden="true"
     data-person-id="<?= (int) $iPersonID ?>"
     data-family-id="<?= (int) $directoryListing['familyId'] ?>"
     data-csrf-token="<?= InputUtils::escapeAttribute((string) $directoryListing['csrfToken']) ?>">
    <div class="modal-dialog">
        <form class="modal-content" id="person-directory-form" novalidate>
            <div class="modal-header">
                <h5 class="modal-title" id="person-directory-modal-title"><i class="fa-solid fa-address-book me-2"></i><?= gettext('Directory Listing') ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= gettext('Close') ?>"></button>
            </div>
            <div class="modal-body">
                <p class="mb-3">
                    <?= gettext('Now:') ?>
                    <span id="person-directory-status"
                          class="badge <?= $directoryListing['listed'] ? 'bg-green-lt text-green' : 'bg-secondary-lt text-secondary' ?>"
                          data-listed="<?= $directoryListing['listed'] ? '1' : '0' ?>"><?= InputUtils::escapeHTML($directoryListing['summary']) ?></span>
                </p>
                <?php if ($directoryListing['selfOptOutDate'] !== '') : ?>
                <div class="alert alert-warning" id="person-directory-self-opt-out">
                    <?= sprintf(
                        InputUtils::escapeHTML(gettext('This person chose on %s not to be listed. List them again only if they asked you to.')),
                        '<time datetime="' . InputUtils::escapeAttribute($directoryListing['selfOptOutDate']) . '" data-format="longdate">' . InputUtils::escapeHTML($directoryListing['selfOptOutDateText']) . '</time>'
                    ) ?>
                </div>
                <?php endif; ?>
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" id="person-directory-listed" name="listed"<?= $directoryListing['listed'] ? ' checked' : '' ?>>
                    <label class="form-check-label" for="person-directory-listed"><?= gettext('List in the church directory (printed and in the Member Portal)') ?></label>
                </div>
                <fieldset class="mt-3" id="person-directory-fields">
                    <legend class="form-label mb-1"><?= gettext('Show in the directory') ?></legend>
                    <?php foreach ($directoryListing['values'] as $directoryField => $directoryValue) : ?>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" id="person-directory-show-<?= $directoryField ?>" name="show-<?= $directoryField ?>"<?= $directoryListing['show'][$directoryField] ? ' checked' : '' ?><?= $directoryFieldsDisabled ?>>
                        <label class="form-check-label" for="person-directory-show-<?= $directoryField ?>"><?= InputUtils::escapeHTML($directoryLabels[$directoryField]) ?>: <span class="text-secondary"><?= InputUtils::escapeHTML($directoryValue) ?></span></label>
                    </div>
                    <?php endforeach; ?>
                    <?php if ($directoryListing['values'] === []) : ?>
                    <div class="form-text" id="person-directory-no-details"><?= gettext('This person has no contact details or dates to show or hide.') ?></div>
                    <?php endif; ?>
                    <?php if (isset($directoryListing['values']['wedding'])) : ?>
                    <div class="form-text" id="person-directory-wedding-hint"><?= gettext('Either spouse disabling the Wedding date hides it.') ?></div>
                    <?php endif; ?>
                </fieldset>
                <div class="form-text mt-3"><?= gettext('The change is noted on the person\'s timeline.') ?></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-link link-secondary" data-bs-dismiss="modal"><?= gettext('Cancel') ?></button>
                <button type="submit" class="btn btn-primary" id="person-directory-save"><?= gettext('Save') ?></button>
            </div>
        </form>
    </div>
</div>
