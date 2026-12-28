<?php

use ChurchCRM\dto\Cart;
use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\view\PersonDeleteGuard;

require SystemURLs::getDocumentRoot() . '/Include/Header.php';

$reportUrl = $sRootPath . '/people/reports/' . InputUtils::escapeAttribute($slug);
$canEdit = AuthenticationManager::getCurrentUser()->isEditRecordsEnabled();
$canDelete = AuthenticationManager::getCurrentUser()->isDeleteRecordsEnabled();
$missingLabels = array_map(static fn (string $key): string => $report['params'][$key]['label'], $missing);
?>
<?php
if ($report['params'] !== []) {
    $presetReport = 'people-' . $slug;
    $presetForm = 'reportFilters';
    require SystemURLs::getDocumentRoot() . '/Include/ReportPresets.php';
}
?>
<div class="card mb-3">
    <div class="card-header">
        <h3 class="card-title"><?= gettext('Filters') ?></h3>
    </div>
    <div class="card-body">
        <form id="reportFilters" method="get" action="<?= $reportUrl ?>">
            <div class="row g-3 align-items-start">
                <?php foreach ($report['params'] as $key => $param) :
                    $id = InputUtils::escapeAttribute($key);
                    $value = $values[$key] ?? null;
                    $isMissing = in_array($key, $missing, true);
                    $invalid = $isMissing && $submitted ? ' is-invalid' : '';
                    ?>
                <div class="<?= in_array($param['type'], ['classification', 'events'], true) ? 'col-md-6 col-lg-4' : 'col-md-4 col-lg-3' ?>">
                    <?php if ($param['type'] === 'checkbox') : ?>
                    <label class="form-label d-none d-md-block">&nbsp;</label>
                    <label class="form-check mt-md-2">
                        <input type="checkbox" class="form-check-input" id="<?= $id ?>" name="<?= $id ?>" value="1"<?= $value ? ' checked' : '' ?>>
                        <span class="form-check-label"><?= InputUtils::escapeHTML($param['label']) ?></span>
                    </label>
                    <?php else : ?>
                    <label class="form-label" for="<?= $id ?>"><?= InputUtils::escapeHTML($param['label']) ?></label>
                    <?php endif; ?>
                    <?php if ($param['type'] === 'number') : ?>
                    <input type="number" class="form-control" id="<?= $id ?>" name="<?= $id ?>"
                           min="<?= (int) $param['min'] ?>" max="<?= (int) $param['max'] ?>" value="<?= (int) $value ?>">
                    <?php elseif ($param['type'] === 'date') : ?>
                    <input type="date" class="form-control" id="<?= $id ?>" name="<?= $id ?>" value="<?= InputUtils::escapeAttribute((string) $value) ?>">
                    <?php elseif ($param['type'] === 'classification' || $param['type'] === 'events') : ?>
                    <select class="form-select<?= $invalid ?>" id="<?= $id ?>" name="<?= $id ?>[]" multiple
                            data-placeholder="<?= InputUtils::escapeAttribute($param['type'] === 'classification' ? gettext('All Classifications') : gettext('Choose events')) ?>">
                        <?php foreach ($options[$key] as $optionId => $label) : ?>
                        <option value="<?= (int) $optionId ?>"<?= in_array((int) $optionId, (array) $value, true) ? ' selected' : '' ?>><?= InputUtils::escapeHTML($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php elseif ($param['type'] !== 'checkbox') : ?>
                    <select class="form-select<?= $invalid ?>" id="<?= $id ?>" name="<?= $id ?>">
                        <?php if ($param['type'] !== 'month') : ?>
                        <option value=""><?= InputUtils::escapeHTML($param['placeholder'] ?? gettext('Choose...')) ?></option>
                        <?php endif; ?>
                        <?php foreach ($options[$key] as $optionId => $label) : ?>
                        <option value="<?= (int) $optionId ?>"<?= (int) $optionId === (int) $value && $value !== null ? ' selected' : '' ?>><?= InputUtils::escapeHTML($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php endif; ?>
                    <?php if (!empty($param['help'])) : ?>
                    <div class="form-text"><?= InputUtils::escapeHTML($param['help']) ?></div>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
                <div class="col-auto">
                    <label class="form-label d-none d-md-block">&nbsp;</label>
                    <button type="submit" id="runReport" class="btn btn-primary">
                        <i class="fa-solid fa-play me-1"></i><?= gettext('Run Report') ?>
                    </button>
                </div>
            </div>
        </form>
    </div>
</div>

<?php if ($rows === null) : ?>
<div class="alert alert-info" id="reportMissing">
    <?= InputUtils::escapeHTML(sprintf(gettext('Choose %s to run this report.'), implode(', ', $missingLabels))) ?>
</div>
<?php else : ?>
<?php if ($attendance !== null) {
    require __DIR__ . '/partials/attendance-summary.php';
} ?>
<div class="card">
    <div class="card-header d-flex align-items-center flex-wrap gap-2">
        <h3 class="card-title mb-0">
            <?= gettext('Results') ?>
            <span id="resultCount" class="badge bg-primary text-white ms-2"><?= count($rows) ?></span>
        </h3>
        <div class="ms-auto btn-list">
            <button type="button" id="addAllToCart" class="btn btn-sm btn-outline-primary"<?= $rows === [] ? ' disabled' : '' ?>>
                <i class="fa-solid fa-cart-plus me-1"></i><?= gettext('Add All to Cart') ?>
            </button>
            <button type="button" id="printLabels" class="btn btn-sm btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#labelsModal"<?= $rows === [] ? ' disabled' : '' ?>>
                <i class="fa-solid fa-tags me-1"></i><?= gettext('Print Labels') ?>
            </button>
            <?php if (AuthenticationManager::getCurrentUser()->canExportPeopleLists()): ?>
                <a id="downloadCsv" class="btn btn-sm btn-outline-secondary" href="<?= $reportUrl ?>/csv<?= $csvQuery !== '' ? '?' . InputUtils::escapeAttribute($csvQuery) : '' ?>">
                    <i class="fa-solid fa-file-csv me-1"></i><?= gettext('Download CSV') ?>
                </a>
            <?php endif; ?>
        </div>
    </div>
    <?php $inactiveFamilyCount = count(array_filter($rows, static fn (array $row): bool => !empty($row['FamilyInactive']))); ?>
    <?php if ($inactiveFamilyCount > 0) : ?>
    <div class="alert alert-warning m-3" id="inactiveFamilyNotice">
        <?= InputUtils::escapeHTML(sprintf(ngettext('%d person in this list belongs to an inactive family. Check before adding to the cart or printing labels.', '%d people in this list belong to inactive families. Check before adding to the cart or printing labels.', $inactiveFamilyCount), $inactiveFamilyCount)) ?>
    </div>
    <?php endif; ?>
    <div class="table-clip-x">
        <table id="reportResults" class="table table-vcenter table-hover card-table">
            <thead>
                <tr>
                    <?php foreach ($report['columns'] as $label) : ?>
                    <th><?= InputUtils::escapeHTML($label) ?></th>
                    <?php endforeach; ?>
                    <th class="text-center no-export w-1"><?= gettext('Actions') ?></th>
                </tr>
            </thead>
            <tbody>
                <?php if ($rows === []) : ?>
                <tr>
                    <td colspan="<?= count($report['columns']) + 1 ?>" class="text-secondary"><?= $attendance !== null && $attendance['totalEvents'] === 0 ? gettext('No events match these filters.') : gettext('No people match these filters.') ?></td>
                </tr>
                <?php endif; ?>
                <?php foreach ($rows as $row) :
                    $personId = (int) $row['Id'];
                    $inCart = Cart::hasPerson($personId);
                    ?>
                <tr data-person-id="<?= $personId ?>"<?= !empty($row['BelowThreshold']) ? ' data-below-threshold="true"' : '' ?>>
                    <?php foreach (array_keys($report['columns']) as $column) : ?>
                    <?php if ($column === 'Name') : ?>
                    <td>
                        <a href="<?= $sRootPath ?>/people/view/<?= $personId ?>"><?= InputUtils::escapeHTML($row['Name']) ?></a>
                        <?php if (!empty($row['FamilyInactive']) || !empty($row['InactiveFamily'])) : ?>
                        <span class="badge bg-warning-lt text-warning ms-1 inactive-family"><i class="fa-solid fa-power-off me-1"></i><?= gettext('This Family is Inactive') ?></span>
                        <?php endif; ?>
                    </td>
                    <?php elseif ($column === 'Percentage' && $row['BelowThreshold']) : ?>
                    <td>
                        <span class="badge bg-danger-lt text-danger" title="<?= InputUtils::escapeAttribute(gettext('Below Threshold')) ?>">
                            <i class="fa-solid fa-triangle-exclamation me-1"></i><?= InputUtils::escapeHTML($row[$column]) ?>
                        </span>
                    </td>
                    <?php else : ?>
                    <td><?= InputUtils::escapeHTML((string) ($row[$column] ?? '')) ?></td>
                    <?php endif; ?>
                    <?php endforeach; ?>
                    <td class="w-1">
                        <div class="dropdown">
                            <button class="btn btn-sm btn-ghost-secondary" type="button" data-bs-toggle="dropdown" data-bs-display="static" aria-expanded="false">
                                <i class="fa-solid fa-ellipsis-vertical"></i>
                            </button>
                            <div class="dropdown-menu dropdown-menu-end">
                                <a class="dropdown-item" href="<?= $sRootPath ?>/people/view/<?= $personId ?>">
                                    <i class="fa-solid fa-eye me-2"></i><?= gettext('View') ?>
                                </a>
                                <?php if ($canEdit) : ?>
                                <a class="dropdown-item" href="<?= $sRootPath ?>/people/person/<?= $personId ?>/edit">
                                    <i class="fa-solid fa-pencil me-2"></i><?= gettext('Edit') ?>
                                </a>
                                <?php endif; ?>
                                <?php if (!empty($row['FamilyId'])) : ?>
                                <a class="dropdown-item" href="<?= $sRootPath ?>/people/family/<?= (int) $row['FamilyId'] ?>">
                                    <i class="fa-solid fa-users me-2"></i><?= gettext('View Family') ?>
                                </a>
                                <?php endif; ?>
                                <div class="dropdown-divider"></div>
                                <button type="button"
                                        class="dropdown-item <?= $inCart ? 'RemoveFromCart text-danger' : 'AddToCart' ?>"
                                        data-cart-id="<?= $personId ?>"
                                        data-cart-type="person"
                                        data-label-add="<?= InputUtils::escapeAttribute(gettext('Add to Cart')) ?>"
                                        data-label-remove="<?= InputUtils::escapeAttribute(gettext('Remove from Cart')) ?>">
                                    <i class="<?= $inCart ? 'fa-solid fa-box-open' : 'fa-solid fa-cart-shopping' ?> me-2"></i>
                                    <span class="cart-label"><?= $inCart ? gettext('Remove from Cart') : gettext('Add to Cart') ?></span>
                                </button>
                                <?php if ($canDelete) : ?>
                                <div class="dropdown-divider"></div>
                                <button type="button" class="dropdown-item text-danger delete-person"
                                        data-person_id="<?= $personId ?>"
                                        data-person_name="<?= InputUtils::escapeAttribute($row['Name']) ?>"<?= PersonDeleteGuard::attributes((int) $personId) ?>>
                                    <i class="fa-solid fa-trash me-2"></i><?= gettext('Delete') ?>
                                </button>
                                <?php endif; ?>
                            </div>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php
$labelsIntro = gettext('Mailing labels for the people in this report. A person with no address of their own is addressed at their family address.');
$labelsHiddenFields = ['report' => $slug] + $reportParams;
$labelsGrouping = $report['labelGrouping'] ?? null;
require __DIR__ . '/partials/labels-modal.php';
?>
<?php endif; ?>

<script nonce="<?= SystemURLs::getCSPNonce() ?>">
    $(document).ready(function () {
        document.querySelectorAll('#reportFilters select[multiple]').forEach(function (select) {
            new window.TomSelect(select, {
                plugins: ['remove_button'],
                hideSelected: true,
                hidePlaceholder: true,
                placeholder: select.dataset.placeholder
            });
        });

        $('#reportFilters').on('change', 'select', function () {
            this.classList.remove('is-invalid');
        });

        $('#addAllToCart').on('click', function () {
            var ids = $('#reportResults tbody tr[data-person-id]').map(function () {
                return parseInt(this.dataset.personId, 10);
            }).get();
            if (ids.length > 0) {
                window.CRM.cartManager.addPerson(ids);
            }
        });
    });
</script>
<?php if ($attendance !== null) : ?>
<script src="<?= SystemURLs::assetVersioned('/skin/v2/people-attendance-report.min.js') ?>"></script>
<?php endif; ?>
<?php
require SystemURLs::getDocumentRoot() . '/Include/Footer.php';
