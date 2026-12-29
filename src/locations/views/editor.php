<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\InputUtils;

require SystemURLs::getDocumentRoot() . '/Include/Header.php';

$value = static fn (string $field): string => InputUtils::escapeAttribute((string) ($place[$field] ?? ''));
$isActive = $place['IsActive'] ?? true;
$showAddress = $place['ShowAddress'] ?? true;
?>

<form id="placeForm" class="card" novalidate data-place-id="<?= (int) ($place['Id'] ?? 0) ?>">
  <div class="card-body">
    <div class="mb-3">
      <label for="placeName" class="form-label required"><?= gettext('Name') ?></label>
      <input type="text" class="form-control" id="placeName" name="Name" maxlength="256" required autofocus value="<?= $value('Name') ?>">
    </div>

    <h3 class="card-title mt-4"><?= gettext('Address') ?></h3>
    <div class="mb-3">
      <label for="placeAddress" class="form-label"><?= gettext('Street Address') ?></label>
      <input type="text" class="form-control" id="placeAddress" name="Address" maxlength="255" autocomplete="street-address" value="<?= $value('Address') ?>">
    </div>
    <div class="row">
      <div class="col-md-6 mb-3">
        <label for="placeCity" class="form-label"><?= gettext('City') ?></label>
        <input type="text" class="form-control" id="placeCity" name="City" maxlength="255" value="<?= $value('City') ?>">
      </div>
      <div class="col-md-3 col-6 mb-3">
        <label for="placeState" class="form-label"><?= gettext('State') ?></label>
        <input type="text" class="form-control" id="placeState" name="State" maxlength="45" value="<?= $value('State') ?>">
      </div>
      <div class="col-md-3 col-6 mb-3">
        <label for="placeZip" class="form-label"><?= gettext('ZIP Code') ?></label>
        <input type="text" class="form-control" id="placeZip" name="Zip" maxlength="45" value="<?= $value('Zip') ?>">
      </div>
    </div>
    <div class="mb-3">
      <label for="placeCountry" class="form-label"><?= gettext('Country') ?></label>
      <input type="text" class="form-control" id="placeCountry" name="Country" maxlength="45" value="<?= $value('Country') ?>">
    </div>
    <div class="mb-3">
      <label class="form-check form-switch">
        <input class="form-check-input" type="checkbox" id="placeShowAddress" name="ShowAddress" <?= $showAddress ? 'checked' : '' ?>>
        <span class="form-check-label"><?= gettext('Show the street address to members') ?></span>
      </label>
      <div class="form-text"><?= gettext('Members see the street address only when this is on. Staff who can edit this place always see it.') ?></div>
    </div>

    <h3 class="card-title mt-4"><?= gettext('Contact Information') ?></h3>
    <div class="row">
      <div class="col-md-6 mb-3">
        <label for="placePhone" class="form-label"><?= gettext('Phone') ?></label>
        <input type="tel" class="form-control" id="placePhone" name="Phone" maxlength="45" value="<?= $value('Phone') ?>">
      </div>
      <div class="col-md-6 mb-3">
        <label for="placeEmail" class="form-label"><?= gettext('Email') ?></label>
        <input type="email" class="form-control" id="placeEmail" name="Email" maxlength="255" value="<?= $value('Email') ?>">
      </div>
    </div>
    <div class="mb-3">
      <label for="placeTimezone" class="form-label"><?= gettext('Time Zone') ?></label>
      <select class="form-select" id="placeTimezone" name="Timezone">
        <option value=""><?= gettext('Church time zone') ?></option>
        <?php foreach ($timezones as $timezone): ?>
          <option value="<?= InputUtils::escapeAttribute($timezone) ?>" <?= ($place['Timezone'] ?? null) === $timezone ? 'selected' : '' ?>><?= InputUtils::escapeHTML($timezone) ?></option>
        <?php endforeach; ?>
      </select>
    </div>

    <div class="mb-3">
      <label class="form-check form-switch">
        <input class="form-check-input" type="checkbox" id="placeIsActive" name="IsActive" <?= $isActive ? 'checked' : '' ?>>
        <span class="form-check-label"><?= gettext('Active') ?></span>
      </label>
      <div class="form-text"><?= gettext('Inactive places are left out of place pickers. Records that already use them keep them.') ?></div>
    </div>
  </div>
  <div class="card-footer text-end">
    <a href="<?= $sRootPath ?>/locations/" class="btn btn-link"><?= gettext('Cancel') ?></a>
    <button type="submit" id="placeSave" class="btn btn-primary">
      <i class="fa-solid fa-floppy-disk me-1"></i><?= gettext('Save') ?>
    </button>
  </div>
</form>

<script nonce="<?= SystemURLs::getCSPNonce() ?>" src="<?= SystemURLs::assetVersioned('/skin/v2/locations.min.js') ?>"></script>

<?php require SystemURLs::getDocumentRoot() . '/Include/Footer.php'; ?>
