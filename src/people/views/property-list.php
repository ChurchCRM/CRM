<?php
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\view\PageHeader;

$csrfToken = CSRFUtils::generateToken();
$breadcrumbParent = match ($sType) {
    'g' => [gettext('Groups'), '/groups/dashboard'],
    default => [gettext('People'), '/people/dashboard'],
};
$aBreadcrumbs = PageHeader::breadcrumbs(array_filter([
    $breadcrumbParent,
    [$sTypeName . ' ' . gettext('Properties')],
]));
if ($sType === 'p' || $sType === 'f') {
    $sPageHeaderButtons = PageHeader::peopleSettingsButton();
}
require_once __DIR__ . '/../../Include/Header.php';
?>

<div class="container-fluid">
    <div class="card">
        <div class="card-header flex-wrap gap-2">
            <div class="card-title">
                <div class="btn-group btn-group-sm" role="group" aria-label="<?= gettext('Filter by Type') ?>">
                    <a href="<?= $sRootPath ?>/people/properties/p" class="btn btn-outline-secondary <?= $sType === 'p' ? 'active' : '' ?>">
                        <i class="fa-solid fa-person-half-dress me-1"></i><?= gettext('Person') ?>
                    </a>
                    <a href="<?= $sRootPath ?>/people/properties/f" class="btn btn-outline-secondary <?= $sType === 'f' ? 'active' : '' ?>">
                        <i class="fa-solid fa-people-roof me-1"></i><?= gettext('Family') ?>
                    </a>
                    <?php if ($isAdmin): ?>
                    <a href="<?= $sRootPath ?>/people/properties/g" class="btn btn-outline-secondary <?= $sType === 'g' ? 'active' : '' ?>">
                        <i class="fa-solid fa-user-group me-1"></i><?= gettext('Group') ?>
                    </a>
                    <?php endif; ?>
                </div>
            </div>
            <div class="card-options d-flex flex-wrap gap-2">
                <?php if ($isAdmin): ?>
                <a href="<?= $sRootPath ?>/people/properties/types/<?= $sType ?>" class="btn btn-sm btn-outline-secondary">
                    <i class="fa-solid fa-tags me-1"></i><?= gettext('Manage') ?> <?= InputUtils::escapeHTML($sTypeName) ?> <?= gettext('Property Types') ?>
                </a>
                <?php endif; ?>
                <?php if (count($propertyTypes) > 0): ?>
                <button type="button" id="add-many-properties" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#add-many-properties-modal">
                    <i class="fa-solid fa-list me-1"></i><?= gettext('Add Many') ?>
                </button>
                <?php endif; ?>
                <a href="<?= $sRootPath ?>/admin/properties/<?= $sRecordType ?>/new" class="btn btn-sm btn-primary">
                    <i class="fa-solid fa-plus me-1"></i><?= gettext('Add New') ?>
                </a>
            </div>
        </div>
        <div class="table-responsive">
        <table class="table table-hover table-vcenter card-table">
            <thead>
                <tr>
                    <th><?= gettext('Name') ?></th>
                    <th class="d-none d-md-table-cell"><?= gettext('Description') ?></th>
                    <th class="d-none d-md-table-cell"><?= gettext('Prompt') ?></th>
                    <th><?= gettext('Status') ?></th>
                    <th class="text-center w-1"><?= gettext('Count') ?></th>
                    <th class="text-center no-export w-1"><?= gettext('Actions') ?></th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($groups)): ?>
                <tr>
                    <td colspan="6" class="text-center text-body-secondary py-5">
                        <i class="fa-solid fa-inbox fa-3x mb-3 d-block"></i>
                        <?= gettext('No properties defined yet') ?>
                        <br>
                        <a href="<?= $sRootPath ?>/admin/properties/<?= $sRecordType ?>/new" class="btn btn-primary btn-sm mt-3">
                            <i class="fa-solid fa-plus me-1"></i><?= gettext('Add Your First Property') ?>
                        </a>
                    </td>
                </tr>
            <?php else: ?>
                <?php foreach ($groups as $group): ?>
                    <tr class="table-active">
                        <td colspan="6">
                            <span class="fw-bold text-secondary">
                                <i class="fa-solid fa-folder-open me-1"></i><?= InputUtils::escapeHTML($group['name']) ?>
                            </span>
                            <span class="badge bg-primary text-white ms-2"><?= count($group['properties']) ?></span>
                        </td>
                    </tr>
                    <?php foreach ($group['properties'] as $prop): ?>
                    <tr>
                        <td><strong><?= InputUtils::escapeHTML($prop['pro_Name']) ?></strong></td>
                        <td class="d-none d-md-table-cell text-body-secondary"><?= InputUtils::escapeHTML($prop['pro_Description']) ?></td>
                        <td class="d-none d-md-table-cell text-body-secondary"><?= InputUtils::escapeHTML($prop['pro_Prompt']) ?></td>
                        <td>
                            <span class="badge <?= $prop['active'] ? 'bg-success-lt text-success' : 'bg-secondary-lt text-secondary' ?>">
                                <?= $prop['active'] ? gettext('Active') : gettext('Inactive') ?>
                            </span>
                            <?php if ($prop['protected']): ?>
                                <span class="small text-body-secondary d-block"><?= gettext('In Use') ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="text-center property-count">
                            <?php
                            $countHref = match ($sType) {
                                'p' => $sRootPath . '/people/list?Property=' . (int) $prop['pro_ID'] . '&personActiveStatus=all&familyActiveStatus=all',
                                'f' => $sRootPath . '/people/family/?Property=' . (int) $prop['pro_ID'] . '&familyActiveStatus=all',
                                default => null,
                            };
                            ?>
                            <?php if ($countHref !== null): ?>
                                <a href="<?= InputUtils::escapeAttribute($countHref) ?>" class="property-count-link"><?= (int) $prop['count'] ?></a>
                            <?php else: ?>
                                <?= (int) $prop['count'] ?>
                            <?php endif; ?>
                        </td>
                        <td class="text-center w-1">
                            <div class="dropdown">
                                <button class="btn btn-sm btn-ghost-secondary" type="button" data-bs-toggle="dropdown" data-bs-display="static" aria-expanded="false" aria-label="<?= gettext('Actions') ?>">
                                    <i class="fa-solid fa-ellipsis-vertical"></i>
                                </button>
                                <div class="dropdown-menu dropdown-menu-end">
                                    <a class="dropdown-item" href="<?= $sRootPath ?>/admin/properties/<?= (int) $prop['pro_ID'] ?>/edit">
                                        <i class="fa-solid fa-pencil me-2"></i><?= gettext('Edit') ?>
                                    </a>
                                    <?php if (!$prop['protected'] || !$prop['active']): ?>
                                    <form method="post" action="<?= $sRootPath ?>/people/properties/<?= (int) $prop['pro_ID'] ?>/status">
                                        <input type="hidden" name="csrf_token" value="<?= InputUtils::escapeAttribute($csrfToken) ?>">
                                        <button type="submit" class="dropdown-item" name="active" value="<?= $prop['active'] ? '0' : '1' ?>">
                                            <i class="fa-solid <?= $prop['active'] ? 'fa-toggle-off' : 'fa-toggle-on' ?> me-2"></i>
                                            <?= $prop['active'] ? gettext('Set Inactive') : gettext('Set Active') ?>
                                        </button>
                                    </form>
                                    <?php endif; ?>
                                    <?php if (!$prop['protected']): ?>
                                    <div class="dropdown-divider"></div>
                                    <button class="dropdown-item text-danger delete-property-btn"
                                        data-property-id="<?= (int) $prop['pro_ID'] ?>"
                                        data-property-name="<?= InputUtils::escapeAttribute($prop['pro_Name']) ?>"
                                        data-csrf-token="<?= InputUtils::escapeAttribute($csrfToken) ?>">
                                        <i class="fa-solid fa-trash me-2"></i><?= gettext('Delete') ?>
                                    </button>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
        </div>
    </div>
</div>

<?php if (count($propertyTypes) > 0): ?>
<div class="modal fade" id="add-many-properties-modal" tabindex="-1" aria-labelledby="add-many-properties-title" aria-hidden="true">
    <div class="modal-dialog">
        <form class="modal-content" id="add-many-properties-form" data-class="<?= InputUtils::escapeAttribute($sType) ?>" data-csrf-token="<?= InputUtils::escapeAttribute($csrfToken) ?>">
            <div class="modal-header">
                <h5 class="modal-title" id="add-many-properties-title"><?= gettext('Add Many') ?> <?= InputUtils::escapeHTML($sTypeName) ?> <?= gettext('Properties') ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= gettext('Close') ?>"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label" for="add-many-type"><?= gettext('Type') ?></label>
                    <select class="form-select" id="add-many-type" name="propertyTypeId" required>
                        <?php foreach ($propertyTypes as $propertyType): ?>
                        <option value="<?= (int) $propertyType->getPrtId() ?>"><?= InputUtils::escapeHTML($propertyType->getPrtName()) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="form-label" for="add-many-names"><?= gettext('Property names, one per line') ?></label>
                    <textarea class="form-control" id="add-many-names" name="names" rows="10" required></textarea>
                    <div class="form-text"><?= gettext('Blank lines and names already on this list are skipped.') ?></div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= gettext('Cancel') ?></button>
                <button type="submit" class="btn btn-primary" id="add-many-save"><?= gettext('Add Properties') ?></button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script nonce="<?= SystemURLs::getCSPNonce() ?>">
document.addEventListener('DOMContentLoaded', function () {
    var addManyForm = document.getElementById('add-many-properties-form');
    if (addManyForm) {
        addManyForm.addEventListener('submit', function (event) {
            event.preventDefault();
            var saveButton = document.getElementById('add-many-save');
            saveButton.disabled = true;
            window.CRM.AdminAPIRequest({
                method: 'POST',
                path: 'properties/definitions',
                headers: { 'X-CSRF-Token': addManyForm.dataset.csrfToken },
                data: JSON.stringify({
                    class: addManyForm.dataset.class,
                    propertyTypeId: Number(document.getElementById('add-many-type').value),
                    names: document.getElementById('add-many-names').value,
                }),
            }).done(function (result) {
                window.CRM.notify(result.msg, 'success');
                setTimeout(function () { window.location.reload(); }, 1500);
            }).fail(function () {
                saveButton.disabled = false;
            });
        });
    }

    document.querySelectorAll('.delete-property-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var propertyId = this.dataset.propertyId;
            var propertyName = this.dataset.propertyName;
            var csrf = this.dataset.csrfToken;
            window.CRM.confirmAction(
                '<?= gettext("Confirm Property Deletion") ?>',
                '<p class="text-warning"><strong><?= gettext("Warning") ?>:</strong> <?= gettext("Deleting this property will also remove all its assignments from any People, Family, or Group records.") ?></p><p><?= gettext("Delete") ?>: <strong>' + window.CRM.escapeHtml(propertyName) + '</strong></p>',
                function () {
                    window.CRM.AdminAPIRequest({
                        method: 'DELETE',
                        path: 'properties/definition/' + propertyId,
                        headers: { 'X-CSRF-Token': csrf },
                    }).done(function () {
                        btn.closest('tr').remove();
                        window.CRM.notify('<?= gettext("Property deleted") ?>', 'success');
                    });
                },
                { confirmLabel: '<?= gettext("Yes, delete") ?>', cancelLabel: '<?= gettext("Cancel") ?>' }
            );
        });
    });
});
</script>

<?php require_once __DIR__ . '/../../Include/Footer.php'; ?>
