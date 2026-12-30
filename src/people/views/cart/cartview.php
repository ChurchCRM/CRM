<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\InputUtils;

require SystemURLs::getDocumentRoot() . '/Include/Header.php';

$ListTitleText = gettext('Your cart contains') . ' ' . count($cartPeople) . ' ' . gettext('people from') . ' ' . $iNumFamilies . ' ' . gettext('families');
?>

<!-- Cart Functions -->
<div class="card">
  <div class="card-header d-flex align-items-center">
    <h3 class="card-title"><?= gettext('Cart Functions') ?></h3>
  </div>
  <div class="card-body">
    <div class="btn-group flex-wrap" role="group">
      <a href="#" id="emptyCart" class="btn btn-outline-danger emptyCart" title="<?= gettext('Clear all items from cart') ?>"><i class="fa-solid fa-trash me-2"></i><?= gettext('Empty') ?></a>
      <?php if (AuthenticationManager::getCurrentUser()->isManageGroupsEnabled()) { ?>
        <a id="emptyCartToGroup" class="btn btn-outline-primary" title="<?= gettext('Add all cart items to a group') ?>"><i class="fa-solid fa-users me-2"></i><?= gettext('To Group') ?></a>
      <?php }
      if (AuthenticationManager::getCurrentUser()->isAddRecordsEnabled()) { ?>
        <a href="<?= SystemURLs::getRootPath() ?>/people/cart/to-family" class="btn btn-outline-success" title="<?= gettext('Add cart items to a family') ?>"><i class="fa-solid fa-people-roof me-2"></i><?= gettext('To Family') ?></a>
      <?php }
      if (AuthenticationManager::getCurrentUser()->isEditRecordsEnabled()) { ?>
        <button type="button" id="cart-assign-property" class="btn btn-outline-primary js-cart-assign-property" title="<?= InputUtils::escapeAttribute(gettext('Assign a person property to everyone in the cart')) ?>"><i class="fa-solid fa-tag me-2" aria-hidden="true"></i><?= gettext('Assign Property') ?></button>
        <button type="button" id="cart-remove-property" class="btn btn-outline-danger js-cart-remove-property" title="<?= InputUtils::escapeAttribute(gettext('Remove a person property from everyone in the cart')) ?>"><i class="fa-solid fa-xmark me-2" aria-hidden="true"></i><?= gettext('Remove Property') ?></button>
      <?php } ?>
      <a href="<?= SystemURLs::getRootPath() ?>/event/cart-to-event" class="btn btn-outline-info" title="<?= gettext('Check in to an event') ?>"><i class="fa-solid fa-ticket me-2"></i><?= gettext('Check In') ?></a>
      <a href="<?= SystemURLs::getRootPath() ?>/people/map?groupId=0" class="btn btn-outline-info" title="<?= gettext('Map cart items') ?>"><i class="fa-solid fa-map-marker me-2"></i><?= gettext('Map') ?></a>
      <a href="<?= SystemURLs::getRootPath() ?>/people/labels/name-tags?labeltype=74536&labelfont=Times&labelfontsize=36" class="btn btn-outline-secondary" title="<?= gettext('Print name tags') ?>"><i class="fa-solid fa-file-pdf me-2"></i><?= gettext('Tags') ?></a>
      <button type="button" id="cartLabels" class="btn btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#labelsModal" title="<?= gettext('Generate mailing labels') ?>"><i class="fa-solid fa-tags me-2"></i><?= gettext('Labels') ?></button>
    </div>
    <?php if (AuthenticationManager::getCurrentUser()->isEmailEnabled()) { ?>
      <button type="button" class="btn btn-outline-info"
              data-email-composer
              data-email-endpoint="cart/emails"
              data-email-title="<?= InputUtils::escapeAttribute(gettext('Email Cart Members')) ?>">
        <i class="fa-solid fa-paper-plane me-2"></i><?= gettext('Email') ?>
      </button>
    <?php } ?>
    <a href="<?= SystemURLs::getRootPath() ?>/people/reports/directory?cartdir=Cart+Directory" class="btn btn-outline-warning" title="<?= gettext('Generate phone directory') ?>">
      <i class="fa-solid fa-book me-2"></i><?= gettext('Directory') ?>
    </a>
  </div>
</div>

<!-- Cart Listing -->
<div class="card">
  <div class="card-header d-flex align-items-center">
    <h3 class="card-title"><?= $ListTitleText ?></h3>
  </div>
  <div class="card-body">
    <div class="overflow-visible">
      <table class="table table-hover w-100" id="cart-listing-table">
        <thead>
          <tr>
            <th><?= gettext('Name') ?></th>
            <th><?= gettext('Address') ?></th>
            <th><?= gettext('Email') ?></th>
            <th><?= gettext('Classification') ?></th>
            <th><?= gettext('Family Role') ?></th>
            <th class="no-export"><?= gettext('Actions') ?></th>
          </tr>
        </thead>
        <tbody>
          <?php
          /* @var $Person ChurchCRM\Person */
          foreach ($cartPeople as $Person) { ?>
            <tr>
              <td>
                <div class="d-flex align-items-center gap-2">
                  <?php
                    // Render a placeholder image element and let the client-side avatar-loader
                    // fetch avatar info and set photo/initials as appropriate.
                    echo '<img data-image-entity-type="person" data-image-entity-id="' . $Person->getId() . '" class="avatar avatar-sm rounded-circle photo-small me-2" alt="" />';
                  ?>
                  <a href="<?= $Person->getViewURI() ?>"><?= InputUtils::escapeHTML($Person->getFullName()) ?></a>
                </div>
              </td>
              <td><?= InputUtils::escapeHTML($Person->getAddress()) ?></td>
              <td><?= InputUtils::escapeHTML($Person->getEmail()) ?></td>
              <td><?= InputUtils::escapeHTML(gettext($Person->getClassificationName())) ?></td>
              <td><?= InputUtils::escapeHTML(gettext($Person->getFamilyRoleName())) ?></td>
              <td>
                <div class="dropdown">
                  <button class="btn btn-sm btn-ghost-secondary" type="button" data-bs-toggle="dropdown" data-bs-display="static" aria-expanded="false">
                    <i class="fa-solid fa-ellipsis-vertical"></i>
                  </button>
                  <div class="dropdown-menu dropdown-menu-end">
                    <a class="dropdown-item" href="<?= $Person->getViewURI() ?>">
                      <i class="fa-solid fa-eye me-2"></i><?= gettext('View') ?>
                    </a>
                    <?php if (AuthenticationManager::getCurrentUser()->isEditRecordsEnabled()): ?>
                    <a class="dropdown-item" href="<?= SystemURLs::getRootPath() ?>/people/person/<?= $Person->getId() ?>/edit">
                      <i class="fa-solid fa-pencil me-2"></i><?= gettext('Edit') ?>
                    </a>
                    <?php endif; ?>
                    <?php if ($Person->getFamId()) { ?>
                    <a class="dropdown-item" href="<?= SystemURLs::getRootPath() ?>/people/family/<?= $Person->getFamId() ?>">
                      <i class="fa-solid fa-users me-2"></i><?= gettext('View Family') ?>
                    </a>
                    <?php } ?>
                    <div class="dropdown-divider"></div>
                    <button type="button"
                      class="dropdown-item RemoveFromCart text-danger"
                      data-cart-id="<?= $Person->getId() ?>"
                      data-cart-type="person"
                      data-label-add="<?= gettext('Add to Cart') ?>"
                      data-label-remove="<?= gettext('Remove from Cart') ?>">
                      <i class="fa-solid fa-trash me-2"></i>
                      <span class="cart-label"><?= gettext('Remove from Cart') ?></span>
                    </button>
                  </div>
                </div>
              </td>
            </tr>
          <?php } ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<?php
$labelsIntro = gettext('Mailing labels for the people in your cart. A person with no address of their own is addressed at their family address.');
require __DIR__ . '/../partials/labels-modal.php';
?>

<script nonce="<?= SystemURLs::getCSPNonce() ?>">
  $(document).ready(function () {
    $("#cart-listing-table").DataTable(window.CRM.plugin.peopleDataTable);
  });
</script>
<?php if (AuthenticationManager::getCurrentUser()->isEmailEnabled()): ?>
<script src="<?= SystemURLs::assetVersioned('/skin/v2/email-composer.min.js') ?>" defer nonce="<?= SystemURLs::getCSPNonce() ?>"></script>
<?php endif; ?>
<?php
require SystemURLs::getDocumentRoot() . '/Include/Footer.php';
