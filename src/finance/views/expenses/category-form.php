<?php

use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\Utils\InputUtils;

$id = $category?->getId();
$suffix = $id ?? 'new';
$submitted = $errorId === $id && $errors !== [];
$form = $submitted ? $data : [
    'name' => $category?->getName(),
    'fundId' => $category?->getFundId(),
    'approverId' => $category?->getApproverId(),
    'order' => $category?->getOrder() ?? 0,
    'active' => ($category?->getActive() ?? true) ? '1' : '',
];
$formErrors = $submitted ? $errors : [];
$value = static fn (string $key): string => is_scalar($form[$key] ?? null) ? (string) $form[$key] : '';
?>
<form method="post" action="<?= InputUtils::escapeAttribute($categoryUrl . ($id === null ? '' : '/' . $id)) ?>" class="card-body">
    <input type="hidden" name="csrf_token" value="<?= InputUtils::escapeAttribute($csrf) ?>">
    <div class="row g-3">
        <div class="col-md-5">
            <label class="form-label required" for="category-name-<?= $suffix ?>"><?= gettext('Name') ?></label>
            <input class="form-control <?= isset($formErrors['name']) ? 'is-invalid' : '' ?>" id="category-name-<?= $suffix ?>"
                   name="name" value="<?= InputUtils::escapeAttribute($value('name')) ?>" required maxlength="50"
                   <?= isset($formErrors['name']) ? 'aria-invalid="true" aria-describedby="category-name-error-' . $suffix . '"' : '' ?>>
            <?php if (isset($formErrors['name'])): ?>
                <div class="invalid-feedback" id="category-name-error-<?= $suffix ?>"><?= InputUtils::escapeHTML($formErrors['name']) ?></div>
            <?php endif; ?>
        </div>
        <div class="col-8 col-md-5">
            <label class="form-label" for="category-fund-<?= $suffix ?>"><?= gettext('Default Fund') ?></label>
            <select class="form-select <?= isset($formErrors['fundId']) ? 'is-invalid' : '' ?>"
                    id="category-fund-<?= $suffix ?>" name="fundId"
                    <?= isset($formErrors['fundId']) ? 'aria-invalid="true" aria-describedby="category-fund-error-' . $suffix . '"' : '' ?>>
                <option value=""><?= gettext('None') ?></option>
                <?php foreach ($funds as $fund): ?>
                    <option value="<?= (int) $fund->getId() ?>" <?= $value('fundId') === (string) $fund->getId() ? 'selected' : '' ?>>
                        <?= InputUtils::escapeHTML($fund->getName()) ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <?php if (isset($formErrors['fundId'])): ?>
                <div class="invalid-feedback" id="category-fund-error-<?= $suffix ?>"><?= InputUtils::escapeHTML($formErrors['fundId']) ?></div>
            <?php endif; ?>
        </div>
        <div class="col-4 col-md-2">
            <label class="form-label" for="category-order-<?= $suffix ?>"><?= gettext('Order') ?></label>
            <input class="form-control <?= isset($formErrors['order']) ? 'is-invalid' : '' ?>" type="number" id="category-order-<?= $suffix ?>"
                   name="order" value="<?= InputUtils::escapeAttribute($value('order')) ?>" required
                   <?= isset($formErrors['order']) ? 'aria-invalid="true" aria-describedby="category-order-error-' . $suffix . '"' : '' ?>>
            <?php if (isset($formErrors['order'])): ?>
                <div class="invalid-feedback" id="category-order-error-<?= $suffix ?>"><?= InputUtils::escapeHTML($formErrors['order']) ?></div>
            <?php endif; ?>
        </div>
        <div class="col-12 col-md-6">
            <label class="form-label" for="category-approver-<?= $suffix ?>"><?= gettext('Approver') ?></label>
            <select id="category-approver-<?= $suffix ?>" name="approverId" class="person-search <?= isset($formErrors['approverId']) ? 'is-invalid' : '' ?>"
                    data-placeholder="<?= InputUtils::escapeAttribute(gettext('Search by name')) ?>"
                    <?= isset($formErrors['approverId']) ? 'aria-invalid="true" aria-describedby="category-approver-error-' . $suffix . '"' : 'aria-describedby="category-approver-help-' . $suffix . '"' ?>>
                <option value=""></option>
                <?php if ($value('approverId') !== '' && ($approver = PersonQuery::create()->findPk((int) $value('approverId'))) !== null): ?>
                    <option value="<?= (int) $approver->getId() ?>" selected><?= InputUtils::escapeHTML($approver->getFullName()) ?></option>
                <?php endif; ?>
            </select>
            <div class="form-text" id="category-approver-help-<?= $suffix ?>"><?= gettext('Requests in this category wait for them before Finance sees them.') ?></div>
            <?php if (isset($formErrors['approverId'])): ?>
                <div class="invalid-feedback d-block" id="category-approver-error-<?= $suffix ?>"><?= InputUtils::escapeHTML($formErrors['approverId']) ?></div>
            <?php endif; ?>
        </div>
        <div class="col-12">
            <label class="form-check">
                <input class="form-check-input" type="checkbox" name="active" value="1" <?= $value('active') === '1' ? 'checked' : '' ?>>
                <span class="form-check-label"><?= gettext('Active') ?></span>
            </label>
        </div>
    </div>
    <div class="d-flex gap-2">
        <button type="submit" class="btn btn-primary"><?= $id === null ? gettext('Add') : gettext('Save Changes') ?></button>
        <?php if ($id !== null): ?>
            <button type="submit" name="action" value="delete" class="btn btn-outline-danger" data-delete-expense-category formnovalidate>
                <?= gettext('Delete') ?>
            </button>
        <?php endif; ?>
    </div>
</form>
