<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\InputUtils;

/**
 * @var array{id: int, provider: string, changes: list<array{label: string, from: string, to: string}>} $addressSuggestion
 * @var string $addressSuggestionToken
 */
?>
<div class="alert alert-info d-print-none" id="addressSuggestionBanner" role="status"
     data-address-suggestion="<?= (int) $addressSuggestion['id'] ?>"
     data-csrf-token="<?= InputUtils::escapeAttribute($addressSuggestionToken) ?>">
    <div class="d-flex flex-wrap align-items-center gap-3 w-100">
        <div class="flex-fill">
            <h4 class="alert-title mb-1"><?= gettext('Suggested address correction') ?></h4>
            <div class="text-secondary small mb-1"><?= InputUtils::escapeHTML(sprintf(gettext('Matched by %s'), $addressSuggestion['provider'])) ?></div>
            <?php require __DIR__ . '/address-suggestion-changes.php'; ?>
        </div>
        <div class="btn-list">
            <button type="button" class="btn btn-primary" data-suggestion-action="accept">
                <i class="fa-solid fa-check me-1"></i><?= gettext('Accept') ?>
            </button>
            <button type="button" class="btn btn-outline-secondary" data-suggestion-action="dismiss">
                <?= gettext('Dismiss') ?>
            </button>
        </div>
    </div>
</div>
<script src="<?= SystemURLs::assetVersioned('/skin/v2/people-address-suggestions.min.js') ?>"></script>
