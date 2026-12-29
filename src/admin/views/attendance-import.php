<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\InputUtils;

require SystemURLs::getDocumentRoot() . '/Include/Header.php';
?>

<div class="card mb-3">
    <div class="card-body">
        <form id="attendance-import-form" method="post" enctype="multipart/form-data">
            <?= CSRFUtils::getTokenInputField() ?>
            <div class="mb-3">
                <label for="eventId" class="form-label required"><?= gettext('Event') ?></label>
                <select class="form-select" id="eventId" name="eventId" required>
                    <option value=""><?= gettext('Select Event') ?></option>
                    <?php foreach ($events as $event) : ?>
                        <option value="<?= (int) $event->getId() ?>">
                            <?= InputUtils::escapeHTML($event->getTitle()) ?> (<?= InputUtils::escapeHTML(DateTimeUtils::formatDate($event->getStart(), true)) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="mb-3">
                <label for="csvFile" class="form-label required"><?= gettext('CSV File') ?></label>
                <input type="file" class="form-control" id="csvFile" name="csvFile" accept=".csv" required>
                <div class="form-text">
                    <?= gettext('The first row names the columns. The ID column, for example member_id, holds each person\'s External Person ID or person ID.') ?>
                    <?= gettext('Other columns are ignored, and each check-in is recorded at the time of the import.') ?>
                </div>
            </div>
            <button type="submit" class="btn btn-success" id="attendance-import-submit">
                <i class="fa-solid fa-file-import me-2"></i><?= gettext('Import Attendance CSV') ?>
            </button>
        </form>
    </div>
</div>

<div class="card d-none" id="attendance-import-summary" aria-live="polite">
    <div class="card-header">
        <h3 class="card-title"><?= gettext('Import Complete') ?></h3>
    </div>
    <div class="card-body">
        <div class="row g-3 text-center">
            <div class="col-sm-4">
                <div class="text-secondary"><?= gettext('Checked In') ?></div>
                <div class="h2 m-0 text-success" id="summary-checked-in"></div>
            </div>
            <div class="col-sm-4">
                <div class="text-secondary"><?= gettext('Already Checked In') ?></div>
                <div class="h2 m-0" id="summary-already"></div>
            </div>
            <div class="col-sm-4">
                <div class="text-secondary"><?= gettext('Not Found') ?></div>
                <div class="h2 m-0 text-warning" id="summary-not-found"></div>
            </div>
        </div>
        <div class="mt-3 d-none" id="unmatched">
            <h4><?= gettext('Unmatched IDs') ?></h4>
            <div class="d-flex flex-wrap gap-2" id="unmatched-ids"></div>
        </div>
    </div>
    <div class="card-footer">
        <a class="btn btn-outline-primary" id="summary-view-event" href="#">
            <i class="fa-solid fa-user-check me-2"></i><?= gettext('Check-ins') ?>
        </a>
    </div>
</div>

<script src="<?= SystemURLs::assetVersioned('/skin/v2/attendance-import.min.js') ?>"></script>

<?php require SystemURLs::getDocumentRoot() . '/Include/Footer.php'; ?>
