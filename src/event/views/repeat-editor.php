<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\InputUtils;

$sRootPath ??= SystemURLs::getRootPath();

require_once SystemURLs::getDocumentRoot() . '/Include/QuillEditorHelper.php';
require SystemURLs::getDocumentRoot() . '/Include/Header.php';
?>


<div class="card">
    <div class="card-status-top bg-primary"></div>
    <div class="card-header">
        <h3 class="card-title">
            <i class="fa-solid fa-repeat me-2"></i><?= gettext('Create Repeat Events') ?>
        </h3>
    </div>
    <div class="card-body">
        <p class="text-secondary">
            <?= gettext('Use this form to bulk-create a series of recurring events. Each event is created individually and can be edited or deleted independently after creation.') ?>
        </p>

        <form method="POST" action="<?= $sRootPath ?>/event/repeat-editor" name="RepeatEventsForm">
            <!-- Event Template -->
            <div class="card mb-3">
                <div class="card-header bg-surface-secondary">
                    <h5 class="mb-0"><?= gettext('Event Template') ?></h5>
                </div>
                <div class="card-body">
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="typeId" class="form-label fw-bold">
                                    <span class="text-danger">*</span> <?= gettext('Event Type') ?>
                                </label>
                                <?php if ($typeId > 0 && $eventType !== null): ?>
                                    <input type="hidden" name="typeId" value="<?= (int) $typeId ?>">
                                    <div>
                                        <span class="badge bg-info-lt text-info"><?= InputUtils::escapeHTML($typeName) ?></span>
                                        <a href="<?= $sRootPath ?>/event/repeat-editor" class="btn btn-sm btn-outline-secondary ms-2">
                                            <i class="fa-solid fa-arrows-left-right me-1"></i><?= gettext('Change') ?>
                                        </a>
                                    </div>
                                <?php else: ?>
                                    <select name="typeId" id="typeId" class="form-select" required>
                                        <option value=""><?= gettext('Select an event type…') ?></option>
                                        <?php foreach ($allEventTypes as $et): ?>
                                            <option value="<?= (int) $et->getId() ?>"
                                                    data-name="<?= InputUtils::escapeAttribute($et->getName()) ?>">
                                                <?= InputUtils::escapeHTML($et->getName()) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="EventTitle" class="form-label fw-bold">
                                    <span class="text-danger">*</span> <?= gettext('Event Title') ?>
                                </label>
                                <input type="text" name="EventTitle" id="EventTitle" class="form-control"
                                       value="<?= InputUtils::escapeAttribute($typeName) ?>"
                                       maxlength="100" required
                                       placeholder="<?= gettext('e.g., Sunday Worship Service') ?>">
                                <small class="form-text text-secondary"><?= gettext('This title will be used for all generated events.') ?></small>
                            </div>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold"><?= gettext('Event Description') ?></label>
                        <?= getQuillEditorContainer('EventDesc', 'EventDescInput', '', '', 'compact') ?>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold"><?= gettext('Additional Information') ?></label>
                        <small class="form-text text-secondary d-block mb-2">
                            <?= gettext('Optional — sermon notes, materials, or other details copied to every generated event.') ?>
                        </small>
                        <?= getQuillEditorContainer('EventText', 'EventTextInput', '', '', 'compact') ?>
                    </div>
                </div>
            </div>

            <!-- Event Timing — times + date range grouped together because
                 they describe *when* each generated event occurs. The
                 recurrence pattern (what days/months to pick) is separate. -->
            <div class="card mb-3">
                <div class="card-header bg-surface-secondary">
                    <h5 class="mb-0"><?= gettext('Event Timing') ?></h5>
                </div>
                <div class="card-body">
                    <div class="row g-3">
                        <div class="col-md-3">
                            <label for="StartTime" class="form-label fw-bold">
                                <span class="text-danger">*</span> <?= gettext('Start Time') ?>
                            </label>
                            <input type="time" name="StartTime" id="StartTime" class="form-control"
                                   value="<?= InputUtils::escapeAttribute($defStartTime) ?>" required>
                        </div>
                        <div class="col-md-3">
                            <label for="EndTime" class="form-label fw-bold">
                                <span class="text-danger">*</span> <?= gettext('End Time') ?>
                            </label>
                            <input type="time" name="EndTime" id="EndTime" class="form-control"
                                   value="<?= InputUtils::escapeAttribute($defEndTime) ?>" required>
                        </div>
                        <div class="col-md-3">
                            <label for="RangeStart" class="form-label fw-bold">
                                <span class="text-danger">*</span> <?= gettext('From') ?>
                            </label>
                            <input type="date" name="RangeStart" id="RangeStart" class="form-control"
                                   value="<?= InputUtils::escapeAttribute($rangeStart) ?>" required>
                        </div>
                        <div class="col-md-3">
                            <label for="RangeEnd" class="form-label fw-bold">
                                <span class="text-danger">*</span> <?= gettext('To') ?>
                            </label>
                            <input type="date" name="RangeEnd" id="RangeEnd" class="form-control"
                                   value="<?= InputUtils::escapeAttribute($rangeEnd) ?>" required>
                        </div>
                    </div>
                    <small class="form-text text-secondary mt-2 d-block">
                        <?= gettext('Every matching occurrence between From and To will get its own event at the same Start/End time.') ?>
                    </small>
                </div>
            </div>

            <!-- Recurrence Pattern -->
            <div class="card mb-3">
                <div class="card-header bg-surface-secondary">
                    <h5 class="mb-0"><span class="text-danger">*</span> <?= gettext('Recurrence Pattern') ?></h5>
                </div>
                <div class="card-body">
                    <div class="event-recurrence-patterns">
                        <!-- Weekly -->
                        <div class="form-check mb-3 d-flex align-items-center flex-wrap">
                            <input class="form-check-input mt-0 me-2" type="radio" name="RecurType" id="recurWeekly"
                                   value="weekly" <?= ($defRecurType === 'weekly') ? 'checked' : '' ?>>
                            <label class="form-check-label me-3 mb-0" for="recurWeekly"><?= gettext('Every week on') ?></label>
                            <select name="RecurDOW" id="RecurDOW" class="form-select form-select-sm w-auto"
                                <?= ($defRecurType !== 'weekly') ? 'disabled' : '' ?>>
                                <?php
                                $days = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
                                foreach ($days as $day): ?>
                                    <option value="<?= $day ?>" <?= ($defRecurDOW === $day) ? 'selected' : '' ?>><?= gettext($day) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <!-- Monthly -->
                        <div class="form-check mb-3 d-flex align-items-center flex-wrap">
                            <input class="form-check-input mt-0 me-2" type="radio" name="RecurType" id="recurMonthly"
                                   value="monthly" <?= ($defRecurType === 'monthly') ? 'checked' : '' ?>>
                            <label class="form-check-label me-3 mb-0" for="recurMonthly"><?= gettext('Every month on the') ?></label>
                            <select name="RecurDOM" id="RecurDOM" class="form-select form-select-sm w-auto"
                                <?= ($defRecurType !== 'monthly') ? 'disabled' : '' ?>>
                                <?php for ($d = 1; $d <= 31; $d++): ?>
                                    <option value="<?= $d ?>" <?= ($defRecurDOM === $d) ? 'selected' : '' ?>>
                                        <?= DateTimeUtils::formatDayOfMonth($d) ?>
                                    </option>
                                <?php endfor; ?>
                            </select>
                        </div>

                        <!-- Nth weekday of the month -->
                        <div class="form-check mb-3 d-flex align-items-center flex-wrap row-gap-2">
                            <input class="form-check-input mt-0 me-2" type="radio" name="RecurType" id="recurMonthlyWeekday"
                                   value="monthly-weekday">
                            <label class="form-check-label me-3 mb-0" for="recurMonthlyWeekday"><?= gettext('Every month on the') ?></label>
                            <select name="RecurWOM" id="RecurWOM" class="form-select form-select-sm w-auto me-2"
                                    aria-label="<?= gettext('Week of the month') ?>" disabled>
                                <?php foreach ([1 => gettext('1st'), 2 => gettext('2nd'), 3 => gettext('3rd'), 4 => gettext('4th'), 5 => gettext('5th')] as $week => $label): ?>
                                    <option value="<?= $week ?>"><?= $label ?></option>
                                <?php endforeach; ?>
                            </select>
                            <select name="RecurDOW" id="RecurMonthDOW" class="form-select form-select-sm w-auto me-2"
                                    aria-label="<?= gettext('Day of the week') ?>" disabled>
                                <?php foreach ($days as $day): ?>
                                    <option value="<?= $day ?>" <?= ($defRecurDOW === $day) ? 'selected' : '' ?>><?= gettext($day) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <small class="text-secondary"><?= gettext('Months without a 5th one are skipped.') ?></small>
                        </div>

                        <!-- Yearly -->
                        <div class="form-check mb-3 d-flex align-items-center flex-wrap">
                            <input class="form-check-input mt-0 me-2" type="radio" name="RecurType" id="recurYearly"
                                   value="yearly" <?= ($defRecurType === 'yearly') ? 'checked' : '' ?>>
                            <label class="form-check-label me-3 mb-0" for="recurYearly"><?= gettext('Every year on') ?></label>
                            <input type="text" name="RecurDOY" id="RecurDOY" class="form-control form-control-sm field-w-100"
                                   placeholder="MM-DD"
                                   value="<?= InputUtils::escapeAttribute($defRecurDOY) ?>"
                                   pattern="\d{2}-\d{2}" title="<?= gettext('Format: MM-DD (e.g. 04-12 for April 12)') ?>"
                                <?= ($defRecurType !== 'yearly') ? 'disabled' : '' ?>>
                            <small class="text-secondary ms-2"><?= gettext('Format: MM-DD (e.g. 04-12 for April 12)') ?></small>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Optional Settings -->
            <div class="card mb-3">
                <div class="card-header bg-surface-secondary">
                    <h5 class="mb-0"><?= gettext('Optional Settings') ?></h5>
                </div>
                <div class="card-body">
                    <div class="row">
                        <?php if ($allCalendars->count() > 0): ?>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label class="form-label fw-bold"><?= gettext('Pin to Calendars') ?></label>
                                <?php foreach ($allCalendars as $calendar): ?>
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" name="PinnedCalendars[]"
                                               id="cal_<?= (int) $calendar->getId() ?>"
                                               value="<?= (int) $calendar->getId() ?>">
                                        <label class="form-check-label" for="cal_<?= (int) $calendar->getId() ?>">
                                            <?= InputUtils::escapeHTML($calendar->getName()) ?>
                                        </label>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <?php endif; ?>

                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="LinkedGroupId" class="form-label fw-bold"><?= gettext('Linked Group') ?></label>
                                <select name="LinkedGroupId" id="LinkedGroupId" class="form-select">
                                    <option value="0"><?= gettext('No Group (Select for Kiosk Check-in)') ?></option>
                                    <?php foreach ($allGroups as $group): ?>
                                        <option value="<?= (int) $group->getId() ?>">
                                            <?= InputUtils::escapeHTML($group->getName()) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <small class="form-text text-secondary">
                                    <?= gettext('Link events to a group for Kiosk check-in functionality.') ?>
                                </small>
                            </div>
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="LocationId" class="form-label fw-bold"><?= gettext('Location') ?></label>
                                <select name="LocationId" id="LocationId" class="form-select">
                                    <option value="0"><?= gettext('No location') ?></option>
                                    <?php foreach ($places as $place): ?>
                                        <option value="<?= (int) $place['Id'] ?>"><?= InputUtils::escapeHTML($place['Name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label for="Room" class="form-label fw-bold"><?= gettext('Room') ?></label>
                                <input type="text" name="Room" id="Room" class="form-control" maxlength="100"
                                       placeholder="<?= InputUtils::escapeAttribute(gettext('e.g. Fellowship Hall')) ?>">
                            </div>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label fw-bold"><?= gettext('Event Status') ?></label>
                        <div class="btn-group" role="group">
                            <input type="radio" class="btn-check" name="EventStatus" id="statusActive" value="0" checked autocomplete="off">
                            <label class="btn btn-outline-success" for="statusActive">
                                <i class="fa-solid fa-check me-1"></i><?= gettext('Active') ?>
                            </label>
                            <input type="radio" class="btn-check" name="EventStatus" id="statusInactive" value="1" autocomplete="off">
                            <label class="btn btn-outline-secondary" for="statusInactive">
                                <i class="fa-solid fa-ban me-1"></i><?= gettext('Inactive') ?>
                            </label>
                        </div>
                    </div>
                </div>
            </div>

            <div class="d-flex justify-content-between">
                <a href="<?= $sRootPath ?>/event/dashboard" class="btn btn-outline-secondary">
                    <i class="fa-solid fa-xmark me-1"></i><?= gettext('Cancel') ?>
                </a>
                <button type="submit" name="CreateRepeat" value="1" class="btn btn-primary btn-lg">
                    <i class="fa-solid fa-repeat me-1"></i><?= gettext('Create Repeat Events') ?>
                </button>
            </div>
        </form>
    </div>
</div>

<script src="<?= SystemURLs::assetVersioned('/skin/v2/quill-editor.min.js') ?>"></script>
<script src="<?= SystemURLs::assetVersioned('/skin/v2/repeat-event-editor.min.js') ?>"></script>

<script nonce="<?= SystemURLs::getCSPNonce() ?>">
    (function() {
        <?= getQuillEditorInitScript('EventDesc', 'EventDescInput', gettext("Enter event description..."), false) ?>
    })();

    (function() {
        <?= getQuillEditorInitScript('EventText', 'EventTextInput', gettext("Enter sermon notes or event text..."), false) ?>
    })();
</script>

<?php require SystemURLs::getDocumentRoot() . '/Include/Footer.php'; ?>
