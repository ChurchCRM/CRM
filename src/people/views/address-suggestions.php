<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\InputUtils;

require SystemURLs::getDocumentRoot() . '/Include/Header.php';

?>
<div class="card" id="addressSuggestionList" data-csrf-token="<?= InputUtils::escapeAttribute($csrfToken) ?>">
    <?php if ($suggestions !== []) : ?>
    <div class="card-header" data-suggestion-toolbar>
        <label class="form-check mb-0 me-auto">
            <input class="form-check-input" type="checkbox" id="addressSuggestionSelectAll">
            <span class="form-check-label"><?= gettext('Select All') ?></span>
        </label>
        <button type="button" class="btn btn-primary" id="addressSuggestionAcceptSelected" disabled>
            <i class="fa-solid fa-check-double me-1"></i><?= gettext('Accept Selected') ?>
        </button>
    </div>
    <div class="list-group list-group-flush">
        <?php foreach ($suggestions as $addressSuggestion) : ?>
        <div class="list-group-item" data-address-suggestion="<?= (int) $addressSuggestion['id'] ?>">
            <div class="row g-3 align-items-center">
                <div class="col-auto">
                    <input class="form-check-input" type="checkbox" data-suggestion-select
                           aria-label="<?= InputUtils::escapeAttribute($addressSuggestion['name']) ?>">
                </div>
                <div class="col-10 col-md-4">
                    <a href="<?= InputUtils::escapeAttribute($addressSuggestion['url']) ?>" class="fw-bold"><?= InputUtils::escapeHTML($addressSuggestion['name']) ?></a>
                    <span class="badge bg-secondary-lt ms-1"><?= $addressSuggestion['type'] === 'family' ? gettext('Family') : gettext('Person') ?></span>
                    <div class="text-secondary small text-break"><?= InputUtils::escapeHTML($addressSuggestion['address']) ?></div>
                </div>
                <div class="col-12 col-md">
                    <?php require __DIR__ . '/partials/address-suggestion-changes.php'; ?>
                    <div class="text-secondary small"><?= InputUtils::escapeHTML(sprintf(gettext('Matched by %s'), $addressSuggestion['provider'])) ?></div>
                </div>
                <div class="col-12 col-md-auto">
                    <div class="btn-list">
                        <button type="button" class="btn btn-sm btn-outline-primary" data-suggestion-action="accept"><?= gettext('Accept') ?></button>
                        <button type="button" class="btn btn-sm btn-outline-secondary" data-suggestion-action="dismiss"><?= gettext('Dismiss') ?></button>
                    </div>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <div class="card-body text-center text-secondary<?= $suggestions === [] ? '' : ' d-none' ?>" id="addressSuggestionEmpty">
        <?= gettext('No address suggestions to review.') ?>
    </div>
</div>

<script src="<?= SystemURLs::assetVersioned('/skin/v2/people-address-suggestions.min.js') ?>"></script>
<?php require SystemURLs::getDocumentRoot() . '/Include/Footer.php'; ?>
