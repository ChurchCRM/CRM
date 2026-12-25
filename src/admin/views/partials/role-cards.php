<?php

use ChurchCRM\Utils\InputUtils;

/** @var list<array{group: string, roles: list<array{key: string, name: string, description: string, sensitive: bool, checked: bool, reason: ?string}>}> $roleGroups */
?>
        <?php foreach ($roleGroups as $group): ?>
        <h4 class="mt-3 mb-2"><?= InputUtils::escapeHTML($group['group']) ?></h4>
        <div class="row g-2">
            <?php foreach ($group['roles'] as $role):
                $roleId = 'role-' . str_replace('.', '-', $role['key']);
                $disabled = $role['reason'] !== null;
            ?>
            <div class="col-12 col-md-6">
                <div class="d-flex flex-column h-100" data-cy="role-card" data-role="<?= InputUtils::escapeAttribute($role['key']) ?>">
                <label class="form-selectgroup-item d-block flex-fill">
                    <input type="checkbox" class="form-selectgroup-input" name="roles[]" id="<?= $roleId ?>" value="<?= InputUtils::escapeAttribute($role['key']) ?>"<?= $role['checked'] ? ' checked' : '' ?><?= $disabled ? ' disabled aria-describedby="' . $roleId . '-reason"' : '' ?>>
                    <span class="form-selectgroup-label d-flex align-items-start text-start h-100 p-3">
                        <span class="me-3 pt-1"><span class="form-selectgroup-check"></span></span>
                        <span class="flex-fill">
                            <span class="fw-bold text-body"><?= InputUtils::escapeHTML($role['name']) ?></span>
                            <?php if ($role['sensitive']): ?>
                            <span class="badge bg-warning-lt ms-1"><?= gettext('Needs approval') ?></span>
                            <?php endif; ?>
                            <span class="d-block small text-secondary mt-1"><?= InputUtils::escapeHTML($role['description']) ?></span>
                        </span>
                    </span>
                </label>
                <?php if ($disabled): ?>
                <div class="small text-warning mt-1" id="<?= $roleId ?>-reason" data-cy="role-reason"><i class="fa-solid fa-lock me-1"></i><?= InputUtils::escapeHTML($role['reason']) ?></div>
                <?php endif; ?>
                </div>
                <?php if ($disabled && $role['checked']): ?>
                <input type="hidden" name="roles[]" value="<?= InputUtils::escapeAttribute($role['key']) ?>">
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endforeach; ?>
