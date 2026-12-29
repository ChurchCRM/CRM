<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\InputUtils;

include SystemURLs::getDocumentRoot() . '/Include/Header.php';

$selectedOption = static fn ($person): string => $person === null
    ? ''
    : '<option value="' . (int) $person->getId() . '" selected>' . InputUtils::escapeHTML($person->getFullName()) . '</option>';

$headlessText = static fn (array $families): string => $families === []
    ? ''
    : sprintf(gettext('I understand that the %s family will have no Head of Household after this merge.'), implode(', ', $families));
?>
<div id="person-merge">
    <div class="card mb-3">
        <div class="card-header">
            <h3 class="card-title"><i class="fa-solid fa-user-group me-2"></i><?= gettext('Choose the two records') ?></h3>
        </div>
        <div class="card-body">
            <form method="get" action="<?= $sRootPath ?>/admin/people/merge" id="merge-choose">
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label" for="merge-winner"><?= gettext('Keep this record') ?></label>
                        <select id="merge-winner" name="winner" class="person-search" data-placeholder="<?= InputUtils::escapeAttribute(gettext('Search by name')) ?>"><?= $selectedOption($winner) ?></select>
                        <div class="form-text"><?= gettext('The kept record takes everything from the duplicate.') ?></div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="merge-duplicate"><?= gettext('Duplicate to merge and remove') ?></label>
                        <select id="merge-duplicate" name="duplicate" class="person-search" data-placeholder="<?= InputUtils::escapeAttribute(gettext('Search by name')) ?>"><?= $selectedOption($duplicate) ?></select>
                        <div class="form-text"><?= gettext('The duplicate is removed once everything has moved.') ?></div>
                    </div>
                </div>
                <div class="d-flex flex-wrap gap-2 mt-3">
                    <button type="submit" class="btn btn-primary" id="merge-compare"><i class="fa-solid fa-code-compare me-1"></i><?= gettext('Compare') ?></button>
                    <?php if ($winner !== null && $duplicate !== null) { ?>
                        <a class="btn btn-ghost-secondary" id="merge-swap" href="<?= $sRootPath ?>/admin/people/merge?winner=<?= (int) $duplicate->getId() ?>&amp;duplicate=<?= (int) $winner->getId() ?>"><i class="fa-solid fa-right-left me-1"></i><?= gettext('Swap') ?></a>
                    <?php } ?>
                </div>
            </form>
        </div>
    </div>

    <?php if ($plan !== null) { ?>
        <div class="row row-cards mb-3">
            <?php foreach ([['winner', gettext('Kept record'), 'success'], ['duplicate', gettext('Removed after the merge'), 'danger']] as [$role, $heading, $color]) {
                $record = $plan[$role]; ?>
                <div class="col-md-6">
                    <div class="card" id="merge-summary-<?= $role ?>">
                        <div class="card-status-top bg-<?= $color ?>"></div>
                        <div class="card-body">
                            <div class="text-secondary small text-uppercase mb-1"><?= InputUtils::escapeHTML($heading) ?></div>
                            <h3 class="mb-2">
                                <a href="<?= InputUtils::escapeAttribute($record['url']) ?>"><?= InputUtils::escapeHTML($record['name']) ?></a>
                                <span class="text-secondary fw-normal">#<?= (int) $record['id'] ?></span>
                                <?php if (!$record['active']) { ?><span class="badge bg-secondary-lt text-secondary ms-1"><?= gettext('Inactive') ?></span><?php } ?>
                            </h3>
                            <div class="text-secondary">
                                <?php if ($record['family'] !== null) { ?>
                                    <div><i class="fa-solid fa-people-roof me-2"></i><?= InputUtils::escapeHTML($record['family']) ?> · <?= InputUtils::escapeHTML((string) $record['familyRole']) ?></div>
                                <?php } else { ?>
                                    <div><i class="fa-solid fa-people-roof me-2"></i><?= gettext('Person has no family') ?></div>
                                <?php } ?>
                                <?php if ($record['email'] !== '') { ?>
                                    <div><i class="fa-solid fa-envelope me-2"></i><?= InputUtils::escapeHTML($record['email']) ?></div>
                                <?php } ?>
                                <?php if ($record['userName'] !== null) { ?>
                                    <div><i class="fa-solid fa-user-shield me-2"></i><?= sprintf(gettext('Login: %s'), InputUtils::escapeHTML($record['userName'])) ?></div>
                                <?php } ?>
                            </div>
                        </div>
                    </div>
                </div>
            <?php } ?>
        </div>

        <?php if ($plan['blockers'] !== []) { ?>
            <div class="alert alert-danger" id="merge-blockers" role="alert">
                <h4 class="alert-title"><?= gettext("These records can't be merged") ?></h4>
                <ul class="mb-0">
                    <?php foreach ($plan['blockers'] as $blocker) { ?>
                        <li><?= InputUtils::escapeHTML($blocker) ?></li>
                    <?php } ?>
                </ul>
            </div>
        <?php } else { ?>
            <form id="merge-form"
                  data-winner-id="<?= (int) $plan['winner']['id'] ?>"
                  data-duplicate-id="<?= (int) $plan['duplicate']['id'] ?>"
                  data-duplicate-name="<?= InputUtils::escapeAttribute($plan['duplicate']['name']) ?>"
                  data-winner-name="<?= InputUtils::escapeAttribute($plan['winner']['name']) ?>"
                  data-csrf-token="<?= InputUtils::escapeAttribute((string) $csrfToken) ?>"
                  data-plan-hash="<?= InputUtils::escapeAttribute($plan['planHash']) ?>"
                  data-headless-winner="<?= InputUtils::escapeAttribute($headlessText($plan['headless']['winner'])) ?>"
                  data-headless-duplicate="<?= InputUtils::escapeAttribute($headlessText($plan['headless']['duplicate'])) ?>">
                <div class="card mb-3" id="merge-conflicts">
                    <div class="card-header">
                        <h3 class="card-title"><i class="fa-solid fa-code-compare me-2"></i><?= gettext('Values that differ') ?></h3>
                    </div>
                    <?php if ($plan['conflicts'] === []) { ?>
                        <div class="card-body text-secondary"><?= gettext('The two records hold no conflicting values.') ?></div>
                    <?php } else { ?>
                        <div class="card-body pb-0 text-secondary"><?= gettext('Pick the value the kept record ends up with. The kept value is selected.') ?></div>
                        <div class="table-responsive">
                            <table class="table table-vcenter card-table">
                                <thead>
                                    <tr>
                                        <th><?= gettext('Field') ?></th>
                                        <th><?= gettext('Kept record') ?></th>
                                        <th><?= gettext('Duplicate') ?></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($plan['conflicts'] as $conflict) {
                                        $name = 'pick[' . $conflict['key'] . ']'; ?>
                                        <tr data-pick-key="<?= InputUtils::escapeAttribute($conflict['key']) ?>">
                                            <td class="fw-bold"><?= InputUtils::escapeHTML($conflict['label']) ?></td>
                                            <td>
                                                <label class="form-check mb-0">
                                                    <input class="form-check-input" type="radio" name="<?= InputUtils::escapeAttribute($name) ?>" value="winner" checked>
                                                    <span class="form-check-label"><?= InputUtils::escapeHTML($conflict['winner']) ?></span>
                                                </label>
                                            </td>
                                            <td>
                                                <label class="form-check mb-0">
                                                    <input class="form-check-input" type="radio" name="<?= InputUtils::escapeAttribute($name) ?>" value="duplicate">
                                                    <span class="form-check-label"><?= InputUtils::escapeHTML($conflict['duplicate']) ?></span>
                                                </label>
                                            </td>
                                        </tr>
                                    <?php } ?>
                                </tbody>
                            </table>
                        </div>
                    <?php } ?>
                </div>

                <div class="card mb-3" id="merge-moves">
                    <div class="card-header">
                        <h3 class="card-title"><i class="fa-solid fa-arrow-right-to-bracket me-2"></i><?= sprintf(gettext('What moves to %s'), InputUtils::escapeHTML($plan['winner']['name'])) ?></h3>
                    </div>
                    <div class="list-group list-group-flush">
                        <?php foreach ($plan['moves'] as $move) { ?>
                            <div class="list-group-item d-flex justify-content-between align-items-center" data-move-kind="<?= InputUtils::escapeAttribute($move['label']) ?>">
                                <span><?= InputUtils::escapeHTML($move['label']) ?></span>
                                <span class="badge bg-primary-lt text-primary"><?= (int) $move['count'] ?></span>
                            </div>
                        <?php } ?>
                        <?php foreach ($plan['fills'] as $fill) { ?>
                            <div class="list-group-item d-flex justify-content-between align-items-center gap-2" data-fill="<?= InputUtils::escapeAttribute($fill['label']) ?>">
                                <span><?= sprintf(gettext('%s (empty on the kept record)'), InputUtils::escapeHTML($fill['label'])) ?></span>
                                <span class="text-secondary text-end"><?= InputUtils::escapeHTML($fill['value']) ?></span>
                            </div>
                        <?php } ?>
                        <?php if ($plan['moves'] === [] && $plan['fills'] === []) { ?>
                            <div class="list-group-item text-secondary"><?= gettext('Nothing else is attached to the duplicate.') ?></div>
                        <?php } ?>
                    </div>
                </div>

                <?php if ($plan['account'] !== [] || $plan['warnings'] !== []) { ?>
                    <div class="alert alert-info" id="merge-account" role="alert">
                        <ul class="mb-0">
                            <?php foreach ([...$plan['account'], ...$plan['warnings']] as $line) { ?>
                                <li><?= InputUtils::escapeHTML($line) ?></li>
                            <?php } ?>
                        </ul>
                    </div>
                <?php } ?>

                <div class="alert alert-warning d-none" id="merge-no-head" role="alert">
                    <label class="form-check mb-0">
                        <input class="form-check-input" type="checkbox" id="merge-confirm-no-head">
                        <span class="form-check-label" id="merge-no-head-text"></span>
                    </label>
                </div>

                <div class="card">
                    <div class="card-body d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <span class="text-secondary"><i class="fa-solid fa-triangle-exclamation text-danger me-2"></i><?= sprintf(gettext('A merge cannot be undone. %s is removed once everything has moved.'), InputUtils::escapeHTML($plan['duplicate']['name'])) ?></span>
                        <button type="submit" class="btn btn-danger" id="merge-confirm"><i class="fa-solid fa-code-merge me-1"></i><?= gettext('Merge Records') ?></button>
                    </div>
                </div>
            </form>
        <?php } ?>
    <?php } ?>
</div>

<script src="<?= SystemURLs::assetVersioned('/skin/v2/admin-person-merge.min.js') ?>"></script>
<?php
require SystemURLs::getDocumentRoot() . '/Include/Footer.php';
