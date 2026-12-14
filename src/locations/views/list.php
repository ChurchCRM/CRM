<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\InputUtils;

require SystemURLs::getDocumentRoot() . '/Include/Header.php';
?>

<div class="card">
  <?php if ($places === []): ?>
    <div class="card-body text-center text-body-secondary py-5">
      <i class="fa-solid fa-location-dot mb-3 empty-state-icon"></i>
      <p><?= gettext('No places yet. Add the buildings and addresses your church uses.') ?></p>
      <a href="<?= $sRootPath ?>/locations/new" class="btn btn-primary">
        <i class="fa-solid fa-plus me-1"></i><?= gettext('Add Place') ?>
      </a>
    </div>
  <?php else: ?>
    <div class="card-body table-clip-x">
      <table id="placesTable" class="table table-hover table-vcenter w-100">
        <thead>
          <tr>
            <th class="all"><?= gettext('Name') ?></th>
            <th data-priority="2"><?= gettext('Street Address') ?></th>
            <th data-priority="3"><?= gettext('City') ?></th>
            <th data-priority="5"><?= gettext('Phone') ?></th>
            <th data-priority="6"><?= gettext('Last used') ?></th>
            <th class="text-end" data-priority="4"><?= gettext('Uses') ?></th>
            <th class="text-center" data-priority="1"><?= gettext('Status') ?></th>
            <th class="all w-1 no-export"><span class="visually-hidden"><?= gettext('Actions') ?></span></th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($places as $place): ?>
            <?php $id = (int) $place['Id']; ?>
            <tr data-place-id="<?= $id ?>">
              <td>
                <a href="<?= $sRootPath ?>/locations/<?= $id ?>" class="fw-bold"><?= InputUtils::escapeHTML($place['Name']) ?></a>
              </td>
              <td>
                <?= InputUtils::escapeHTML($place['Address']) ?>
                <?php if (!$place['ShowAddress']): ?>
                  <i class="fa-solid fa-eye-slash text-body-secondary ms-1" title="<?= InputUtils::escapeAttribute(gettext('Hidden from members')) ?>"></i>
                  <span class="visually-hidden"><?= gettext('Hidden from members') ?></span>
                <?php endif; ?>
              </td>
              <td><?= InputUtils::escapeHTML($place['City']) ?></td>
              <td><?= InputUtils::escapeHTML($place['Phone'] ?? '') ?></td>
              <td data-order="<?= InputUtils::escapeAttribute($place['LastUsedAt'] ?? '') ?>"><?= InputUtils::escapeHTML($place['LastUsed']) ?></td>
              <td class="text-end"><?= (int) $place['UseCount'] ?></td>
              <td class="text-center">
                <?php if ($place['IsActive']): ?>
                  <span class="badge bg-green-lt text-green"><?= gettext('Active') ?></span>
                <?php else: ?>
                  <span class="badge bg-secondary-lt text-secondary"><?= gettext('Inactive') ?></span>
                <?php endif; ?>
              </td>
              <td class="w-1">
                <div class="dropdown">
                  <button class="btn btn-sm btn-ghost-secondary" type="button" data-bs-toggle="dropdown" data-bs-display="static" aria-expanded="false" aria-label="<?= InputUtils::escapeAttribute(gettext('Actions')) ?>">
                    <i class="fa-solid fa-ellipsis-vertical"></i>
                  </button>
                  <div class="dropdown-menu dropdown-menu-end">
                    <a class="dropdown-item" href="<?= $sRootPath ?>/locations/<?= $id ?>">
                      <i class="fa-solid fa-pencil me-2"></i><?= gettext('Edit') ?>
                    </a>
                    <button type="button" class="dropdown-item place-set-active" data-place-id="<?= $id ?>" data-active="<?= $place['IsActive'] ? '0' : '1' ?>">
                      <?php if ($place['IsActive']): ?>
                        <i class="fa-solid fa-ban me-2"></i><?= gettext('Deactivate') ?>
                      <?php else: ?>
                        <i class="fa-solid fa-circle-check me-2"></i><?= gettext('Activate') ?>
                      <?php endif; ?>
                    </button>
                    <div class="dropdown-divider"></div>
                    <button type="button" class="dropdown-item text-danger place-delete" data-place-id="<?= $id ?>" data-place-name="<?= InputUtils::escapeAttribute($place['Name']) ?>">
                      <i class="fa-solid fa-trash me-2"></i><?= gettext('Delete') ?>
                    </button>
                  </div>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>

<script nonce="<?= SystemURLs::getCSPNonce() ?>" src="<?= SystemURLs::assetVersioned('/skin/v2/locations.min.js') ?>"></script>

<?php require SystemURLs::getDocumentRoot() . '/Include/Footer.php'; ?>
