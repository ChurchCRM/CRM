<?php
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\InputUtils;

$sRootPath = $sRootPath ?? SystemURLs::getRootPath();
require SystemURLs::getDocumentRoot() . '/Include/Header.php';
?>
<div class="row justify-content-center">
  <div class="col-lg-8">
    <?php if (count($cartPeople) === 0): ?>
      <div class="card">
        <div class="card-body text-center py-5">
          <div class="mb-3">
            <i class="fa-solid fa-cart-arrow-down cart-empty-icon"></i>
          </div>
          <h3 class="text-body-secondary"><?= gettext('Your cart is empty') ?></h3>
          <p class="text-secondary"><?= gettext('Add people to your cart first, then come back to add them to a fundraiser.') ?></p>
        </div>
      </div>
    <?php else: ?>
      <div class="card mb-4">
        <div class="card-header">
          <h3 class="card-title"><?= gettext('People in Cart') ?></h3>
          <span class="badge bg-primary text-white ms-auto" id="cartToFundraiserCount"><?= count($cartPeople) ?></span>
        </div>
        <div class="table-responsive">
          <table class="table table-vcenter" id="cartToFundraiserPeople">
            <thead>
              <tr>
                <th><?= gettext('Name') ?></th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($cartPeople as $person): ?>
                <tr>
                  <td>
                    <a href="<?= $person->getViewURI() ?>"><?= InputUtils::escapeHTML($person->getFullName()) ?></a>
                    <?php if ($person->isDeceased()): ?>
                      <span class="badge bg-secondary-lt text-secondary ms-2"><i class="fa-solid fa-cross me-1"></i><?= gettext('Deceased') ?></span>
                    <?php elseif (!$person->isActive()): ?>
                      <span class="badge bg-secondary-lt text-secondary ms-2"><i class="fa-solid fa-user-slash me-1"></i><?= gettext('Inactive') ?></span>
                    <?php elseif ($person->getFamily()?->isActive() === false): ?>
                      <span class="badge bg-secondary-lt text-secondary ms-2"><i class="fa-solid fa-user-slash me-1"></i><?= gettext('This Family is Inactive') ?></span>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>

      <div class="card">
        <div class="card-header">
          <h3 class="card-title"><?= gettext('Add to Buyer List') ?></h3>
        </div>
        <form method="post" action="<?= $sRootPath ?>/fundraiser/cart-to-fundraiser">
          <?= CSRFUtils::getTokenInputField('cart_to_fundraiser') ?>
          <div class="card-body">
            <p class="text-body-secondary">
              <?= gettext('Everyone in the cart who is not yet a buyer in the fundraiser gets the next free buyer number. The cart is then emptied.') ?>
            </p>
            <label class="form-label" for="fundraiserId"><?= gettext('Select Fundraiser') ?></label>
            <select id="fundraiserId" name="fundraiserId" class="form-select" required>
              <option value="" disabled selected><?= gettext('Choose a fundraiser...') ?></option>
              <?php foreach ($fundraisers as $fundraiser): ?>
                <option value="<?= (int) $fundraiser->getId() ?>"><?= InputUtils::escapeHTML($fundraiser->getTitle()) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="card-footer text-end">
            <a href="<?= $sRootPath ?>/people/cart" class="btn btn-outline-secondary me-2"><?= gettext('Cancel') ?></a>
            <button type="submit" class="btn btn-primary"><?= gettext('Add to Buyer List') ?></button>
          </div>
        </form>
      </div>
    <?php endif; ?>
  </div>
</div>
<?php require SystemURLs::getDocumentRoot() . '/Include/Footer.php'; ?>
