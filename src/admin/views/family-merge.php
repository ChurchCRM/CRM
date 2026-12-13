<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\InputUtils;

include SystemURLs::getDocumentRoot() . '/Include/Header.php';

$selectedOption = static fn ($family): string => $family === null
    ? ''
    : '<option value="' . (int) $family->getId() . '" selected>' . InputUtils::escapeHTML((string) $family->getName()) . ' (#' . (int) $family->getId() . ')</option>';
?>
<div id="family-merge">
    <div class="card mb-3">
        <div class="card-header">
            <h3 class="card-title"><i class="fa-solid fa-people-roof me-2"></i><?= gettext('Choose the two families') ?></h3>
        </div>
        <div class="card-body">
            <form method="get" action="<?= $sRootPath ?>/admin/families/merge" id="family-merge-choose">
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label" for="family-merge-winner"><?= gettext('Keep this family') ?></label>
                        <select id="family-merge-winner" name="winner" class="family-search" data-placeholder="<?= InputUtils::escapeAttribute(gettext('Search by name')) ?>"><?= $selectedOption($winner) ?></select>
                        <div class="form-text"><?= gettext('The kept family takes the members and history of the duplicate.') ?></div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="family-merge-duplicate"><?= gettext('Duplicate family to merge and remove') ?></label>
                        <select id="family-merge-duplicate" name="duplicate" class="family-search" data-placeholder="<?= InputUtils::escapeAttribute(gettext('Search by name')) ?>"><?= $selectedOption($duplicate) ?></select>
                        <div class="form-text"><?= gettext('The duplicate family is removed once everything has moved.') ?></div>
                    </div>
                </div>
                <div class="d-flex flex-wrap gap-2 mt-3">
                    <button type="submit" class="btn btn-primary" id="family-merge-compare"><i class="fa-solid fa-code-compare me-1"></i><?= gettext('Compare') ?></button>
                    <?php if ($winner !== null && $duplicate !== null) { ?>
                        <a class="btn btn-ghost-secondary" id="family-merge-swap" href="<?= $sRootPath ?>/admin/families/merge?winner=<?= (int) $duplicate->getId() ?>&amp;duplicate=<?= (int) $winner->getId() ?>"><i class="fa-solid fa-right-left me-1"></i><?= gettext('Swap') ?></a>
                    <?php } ?>
                </div>
            </form>
        </div>
    </div>

    <?php if ($plan !== null) { ?>
        <div class="row row-cards mb-3">
            <?php foreach ([['winner', gettext('Kept family'), 'success'], ['duplicate', gettext('Removed after the merge'), 'danger']] as [$role, $heading, $color]) {
                $record = $plan[$role]; ?>
                <div class="col-md-6">
                    <div class="card" id="family-merge-summary-<?= $role ?>">
                        <div class="card-status-top bg-<?= $color ?>"></div>
                        <div class="card-body">
                            <div class="text-secondary small text-uppercase mb-1"><?= InputUtils::escapeHTML($heading) ?></div>
                            <h3 class="mb-2">
                                <a href="<?= InputUtils::escapeAttribute($record['url']) ?>"><?= InputUtils::escapeHTML($record['name']) ?></a>
                                <span class="text-secondary fw-normal">#<?= (int) $record['id'] ?></span>
                                <?php if (!$record['active']) { ?><span class="badge bg-secondary-lt text-secondary ms-1"><?= gettext('Inactive') ?></span><?php } ?>
                            </h3>
                            <div class="text-secondary">
                                <div><i class="fa-solid fa-users me-2"></i><?= sprintf(gettext('Members: %d'), (int) $record['memberCount']) ?></div>
                                <?php if ($record['address'] !== '') { ?>
                                    <div><i class="fa-solid fa-location-dot me-2"></i><?= InputUtils::escapeHTML($record['address']) ?></div>
                                <?php } ?>
                                <?php if ($record['envelope'] > 0) { ?>
                                    <div><i class="fa-solid fa-envelope-open-text me-2"></i><?= sprintf(gettext('Envelope #%d'), (int) $record['envelope']) ?></div>
                                <?php } ?>
                            </div>
                        </div>
                    </div>
                </div>
            <?php } ?>
        </div>

        <?php if ($plan['blockers'] !== []) { ?>
            <div class="alert alert-danger" id="family-merge-blockers" role="alert">
                <h4 class="alert-title"><?= gettext("These families can't be merged") ?></h4>
                <ul class="mb-0">
                    <?php foreach ($plan['blockers'] as $blocker) { ?>
                        <li><?= InputUtils::escapeHTML($blocker) ?></li>
                    <?php } ?>
                </ul>
            </div>
        <?php } else { ?>
            <form id="family-merge-form"
                  data-winner-id="<?= (int) $plan['winner']['id'] ?>"
                  data-duplicate-id="<?= (int) $plan['duplicate']['id'] ?>"
                  data-duplicate-name="<?= InputUtils::escapeAttribute($plan['duplicate']['name']) ?>"
                  data-winner-name="<?= InputUtils::escapeAttribute($plan['winner']['name']) ?>"
                  data-csrf-token="<?= InputUtils::escapeAttribute((string) $csrfToken) ?>"
                  data-plan-hash="<?= InputUtils::escapeAttribute($plan['planHash']) ?>">
                <div class="card mb-3" id="family-merge-conflicts">
                    <div class="card-header">
                        <h3 class="card-title"><i class="fa-solid fa-code-compare me-2"></i><?= gettext('Values that differ') ?></h3>
                    </div>
                    <?php if ($plan['conflicts'] === []) { ?>
                        <div class="card-body text-secondary"><?= gettext('The two families hold no conflicting values.') ?></div>
                    <?php } else { ?>
                        <div class="card-body pb-0 text-secondary"><?= gettext('Pick the value the kept family ends up with. The kept value is selected.') ?></div>
                        <div class="table-responsive">
                            <table class="table table-vcenter card-table">
                                <thead>
                                    <tr>
                                        <th><?= gettext('Field') ?></th>
                                        <th><?= gettext('Kept family') ?></th>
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

                <div class="card mb-3" id="family-merge-members">
                    <div class="card-header">
                        <h3 class="card-title"><i class="fa-solid fa-users me-2"></i><?= sprintf(gettext('Members who move to %s'), InputUtils::escapeHTML($plan['winner']['name'])) ?></h3>
                    </div>
                    <div class="list-group list-group-flush">
                        <?php foreach ($plan['members'] as $member) { ?>
                            <div class="list-group-item d-flex justify-content-between align-items-center gap-2" data-member-id="<?= (int) $member['id'] ?>">
                                <span>
                                    <a href="<?= InputUtils::escapeAttribute($member['url']) ?>"><?= InputUtils::escapeHTML($member['name']) ?></a>
                                    <?php if ($member['deceased']) { ?><span class="badge bg-secondary-lt text-secondary ms-1"><?= gettext('Deceased') ?></span><?php } ?>
                                </span>
                                <span class="text-secondary"><?= InputUtils::escapeHTML($member['role']) ?></span>
                            </div>
                        <?php } ?>
                        <?php if ($plan['members'] === []) { ?>
                            <div class="list-group-item text-secondary"><?= gettext('The duplicate family has no members.') ?></div>
                        <?php } ?>
                    </div>
                    <?php if ($plan['samePeople'] !== []) { ?>
                        <div class="card-body border-top" id="family-merge-same-people">
                            <div class="fw-bold mb-1"><?= gettext('These people appear in both families') ?></div>
                            <div class="text-secondary mb-2"><?= gettext('They stay two separate records in the kept family. After this merge, combine each pair with Merge Duplicate People.') ?></div>
                            <ul class="mb-0">
                                <?php foreach ($plan['samePeople'] as $pair) { ?>
                                    <li data-same-person="<?= (int) $pair['duplicate']['id'] ?>">
                                        <?php foreach (['winner', 'duplicate'] as $side) { ?>
                                            <?= $side === 'duplicate' ? '·' : '' ?>
                                            <?= InputUtils::escapeHTML($pair[$side]['name']) ?> (#<?= (int) $pair[$side]['id'] ?>)
                                            <?php if ($pair[$side]['deceased']) { ?><span class="badge bg-secondary-lt text-secondary ms-1"><?= gettext('Deceased') ?></span><?php } ?>
                                        <?php } ?>
                                    </li>
                                <?php } ?>
                            </ul>
                        </div>
                    <?php } ?>
                </div>

                <div class="card mb-3" id="family-merge-moves">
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
                                <span><?= sprintf(gettext('%s (empty on the kept family)'), InputUtils::escapeHTML($fill['label'])) ?></span>
                                <span class="text-secondary text-end"><?= InputUtils::escapeHTML($fill['value']) ?></span>
                            </div>
                        <?php } ?>
                        <?php if ($plan['moves'] === [] && $plan['fills'] === []) { ?>
                            <div class="list-group-item text-secondary"><?= gettext('Nothing else is attached to the duplicate family.') ?></div>
                        <?php } ?>
                    </div>
                </div>

                <div class="alert alert-info" id="family-merge-warnings" role="alert">
                    <ul class="mb-0">
                        <?php foreach ($plan['warnings'] as $line) { ?>
                            <li><?= InputUtils::escapeHTML($line) ?></li>
                        <?php } ?>
                    </ul>
                </div>

                <div class="card">
                    <div class="card-body d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <span class="text-secondary"><i class="fa-solid fa-triangle-exclamation text-danger me-2"></i><?= sprintf(gettext('A merge cannot be undone. The %s family is removed once everything has moved.'), InputUtils::escapeHTML($plan['duplicate']['name'])) ?></span>
                        <button type="submit" class="btn btn-danger" id="family-merge-confirm"><i class="fa-solid fa-code-merge me-1"></i><?= gettext('Merge Families') ?></button>
                    </div>
                </div>
            </form>
        <?php } ?>
    <?php } ?>
</div>

<script src="<?= SystemURLs::assetVersioned('/skin/v2/admin-family-merge.min.js') ?>"></script>
<?php
require SystemURLs::getDocumentRoot() . '/Include/Footer.php';
