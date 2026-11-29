<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\InputUtils;

require SystemURLs::getDocumentRoot() . '/Include/Header.php';
?>

<div class="card mb-3">
    <div class="card-header">
        <h3 class="card-title">
            <?= gettext('Active families with no active people') ?>
            <span id="familyMismatchCount" class="badge bg-primary text-white ms-2"><?= count($families) ?></span>
        </h3>
    </div>
    <div class="table-responsive">
        <table id="familyMismatches" class="table table-vcenter table-hover card-table w-100">
            <thead>
                <tr>
                    <th><?= gettext('Family') ?></th>
                    <th><?= gettext('Problem') ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($families as $family): ?>
                <tr data-family-id="<?= (int) $family->getId() ?>">
                    <td><a href="<?= InputUtils::escapeAttribute($family->getViewURI()) ?>"><?= InputUtils::escapeHTML($family->getName()) ?></a></td>
                    <td><?= gettext('Family is active, but everyone in it is deceased or deactivated') ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="card mb-3">
    <div class="card-header">
        <h3 class="card-title">
            <?= gettext('Active people in deactivated families') ?>
            <span id="personMismatchCount" class="badge bg-primary text-white ms-2"><?= count($people) ?></span>
        </h3>
    </div>
    <div class="table-responsive">
        <table id="personMismatches" class="table table-vcenter table-hover card-table w-100">
            <thead>
                <tr>
                    <th><?= gettext('Person') ?></th>
                    <th><?= gettext('Family') ?></th>
                    <th><?= gettext('Problem') ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($people as $person): ?>
                <?php $family = $person->getFamily(); ?>
                <tr data-person-id="<?= (int) $person->getId() ?>">
                    <td><a href="<?= InputUtils::escapeAttribute($person->getViewURI()) ?>"><?= InputUtils::escapeHTML($person->getFullName()) ?></a></td>
                    <td><a href="<?= InputUtils::escapeAttribute($family->getViewURI()) ?>"><?= InputUtils::escapeHTML($family->getName()) ?></a></td>
                    <td><?= gettext('Person is active, but their family is deactivated') ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<script src="<?= SystemURLs::assetVersioned('/skin/v2/people-status-mismatches.min.js') ?>" nonce="<?= SystemURLs::getCSPNonce() ?>"></script>

<?php require SystemURLs::getDocumentRoot() . '/Include/Footer.php'; ?>
