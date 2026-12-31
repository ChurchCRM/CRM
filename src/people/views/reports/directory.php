<?php

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\ReportPresetService;
use ChurchCRM\Utils\InputUtils;

require SystemURLs::getDocumentRoot() . '/Include/Header.php';

$resetOptionsHref = $sRootPath . '/people/reports/directory?resetDirectoryOptions=1' . ($cartDirectory ? '&cartdir=M' : '');
if (!$cartDirectory) {
    $presetReport = 'directory';
    $presetForm = 'directoryReportForm';
    require SystemURLs::getDocumentRoot() . '/Include/ReportPresets.php';
}
?>
<div class="card">
  <div class="card-body">
    <div class="alert alert-info" id="directory-opt-out-count">
      <i class="fa-solid fa-user-slash me-2" aria-hidden="true"></i><?= InputUtils::escapeHTML(sprintf(gettext('People who asked not to be listed are left out: %d'), $optedOutCount)) ?>
    </div>
    <form method="POST" id="directoryReportForm" action="<?= InputUtils::escapeAttribute($sRootPath . '/people/reports/directory') ?>">
<?php if (!$cartDirectory) : ?>
      <div class="mb-3">
        <div class="form-check">
          <input class="form-check-input" type="checkbox" name="bExcludeInactive" value="1" id="bExcludeInactive"<?= $bExcludeInactiveChecked ? ' checked' : '' ?>>
          <label class="form-check-label" for="bExcludeInactive"><?= gettext('Exclude Inactive Families') ?></label>
        </div>
      </div>

      <div class="mb-3">
        <label class="form-label"><?= gettext('Select classifications to include') ?></label>
        <small class="text-secondary d-block mb-1"><?= gettext('Use the Ctrl key to select more than one') ?></small>
        <select class="form-select" name="sDirClassifications[]" size="5" multiple required>
          <option value="0"<?= $savedOptions !== null && in_array(0, $aDefaultClasses, false) ? ' selected' : '' ?>><?= gettext('Unassigned') ?></option>
          <?php foreach ($classifications as $classification) : ?>
            <option value="<?= (int) $classification->getOptionId() ?>"<?= in_array($classification->getOptionId(), $aDefaultClasses) ? ' selected' : '' ?>><?= InputUtils::escapeHTML(gettext($classification->getOptionName())) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="mb-3">
        <label class="form-label"><?= gettext('Group Membership') ?>:</label>
        <small class="text-secondary d-block mb-1"><?= gettext('Use the Ctrl key to select more than one') ?></small>
        <select class="form-select" name="GroupID[]" size="5" multiple>
          <?php foreach ($groups as $group) : ?>
            <option value="<?= (int) $group->getId() ?>"<?= in_array($group->getId(), $aSelectedGroups) ? ' selected' : '' ?>><?= InputUtils::escapeHTML($group->getName()) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
<?php endif; ?>

      <div class="mb-3">
        <label class="form-label"><?= gettext('Which role is the head of household?') ?></label>
        <small class="text-secondary d-block mb-1"><?= gettext('Use the Ctrl key to select more than one') ?></small>
        <select class="form-select" name="sDirRoleHead[]" size="5" multiple>
          <?php foreach ($familyRoles as $role) : ?>
            <option value="<?= (int) $role->getOptionId() ?>"<?= in_array($role->getOptionId(), $aDirRoleHead) ? ' selected' : '' ?>><?= InputUtils::escapeHTML(gettext($role->getOptionName())) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="mb-3">
        <label class="form-label"><?= gettext('Which role is the spouse?') ?></label>
        <small class="text-secondary d-block mb-1"><?= gettext('Use the Ctrl key to select more than one') ?></small>
        <select class="form-select" name="sDirRoleSpouse[]" size="5" multiple>
          <?php foreach ($familyRoles as $role) : ?>
            <option value="<?= (int) $role->getOptionId() ?>"<?= in_array($role->getOptionId(), $aDirRoleSpouse) ? ' selected' : '' ?>><?= InputUtils::escapeHTML(gettext($role->getOptionName())) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="mb-3">
        <label class="form-label"><?= gettext('Which role is a child?') ?></label>
        <small class="text-secondary d-block mb-1"><?= gettext('Use the Ctrl key to select more than one') ?></small>
        <select class="form-select" name="sDirRoleChild[]" size="5" multiple>
          <?php foreach ($familyRoles as $role) : ?>
            <option value="<?= (int) $role->getOptionId() ?>"<?= in_array($role->getOptionId(), $aDirRoleChild) ? ' selected' : '' ?>><?= InputUtils::escapeHTML(gettext($role->getOptionName())) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="mb-3">
        <label class="form-label"><?= gettext('Information to Include') ?>:</label>
        <div class="row row-cols-2 row-cols-md-3 g-1">
          <?php
          // 'checked' is the default state of the option; 'indent' marks a sub-option
          // of the entry above it. The options flow through a 2/3-column grid, so an
          // indented entry reads as belonging to its neighbour rather than sitting
          // underneath it.
          $checkFields = [
              'bDirAddress'        => ['label' => gettext('Primary Address'), 'checked' => true],
              'bDirMailingAddress' => ['label' => gettext('Mailing Address if Different'), 'checked' => false, 'indent' => true],
              'bDirWedding'        => ['label' => gettext('Wedding Date'), 'checked' => true],
              'bDirBirthday'       => ['label' => gettext('Birthday'), 'checked' => true],
              'bDirFamilyPhone'    => ['label' => gettext('Family Home Phone'), 'checked' => true],
              'bDirFamilyWork'     => ['label' => gettext('Family Work Phone'), 'checked' => true],
              'bDirFamilyCell'     => ['label' => gettext('Family Cell Phone'), 'checked' => true],
              'bDirPersonalPhone'  => ['label' => gettext('Personal Home Phone'), 'checked' => true],
              'bDirPersonalWork'   => ['label' => gettext('Personal Work Phone'), 'checked' => true],
              'bDirPersonalCell'   => ['label' => gettext('Personal Cell Phone'), 'checked' => true],
              'bDirPersonalEmail'  => ['label' => gettext('Personal Email'), 'checked' => true],
              'bDirPersonalWorkEmail' => ['label' => gettext('Personal Work/Other Email'), 'checked' => true],
              'bDirPhoto'          => ['label' => gettext('Photos'), 'checked' => true],
              'bDirClassification' => ['label' => gettext('Classification'), 'checked' => false],
          ];
          foreach ($checkFields as $name => $field) :
              $showKey = $showFieldMap[$name];
              $isChecked = $savedShow !== null ? !empty($savedShow[$showKey]) : $field['checked'];
              ?>
            <div class="col">
              <div class="form-check<?= !empty($field['indent']) ? ' ms-4' : '' ?>">
                <input class="form-check-input" type="checkbox" name="<?= $name ?>" value="1" id="<?= $name ?>" <?= $isChecked ? 'checked' : '' ?>>
                <label class="form-check-label" for="<?= $name ?>"><?= $field['label'] ?></label>
              </div>
            </div>
          <?php endforeach; ?>
          <?php foreach ($customFields as $customField) :
              $customOrder = (int) $customField->getOrder();
              $customName = 'bCustom' . $customOrder;
              $customChecked = $savedCustomOrders === null || in_array($customOrder, $savedCustomOrders, true);
              ?>
            <div class="col">
              <div class="form-check">
                <input class="form-check-input" type="checkbox" name="<?= $customName ?>" value="1" id="<?= $customName ?>" data-preset-field="<?= InputUtils::escapeAttribute(ReportPresetService::directoryCustomFieldKey($customField)) ?>"<?= $customChecked ? ' checked' : '' ?>>
                <label class="form-check-label" for="<?= $customName ?>"><?= InputUtils::escapeHTML($customField->getName()) ?></label>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      </div>

      <div class="mb-3 col-12 col-sm-6 col-md-4">
        <label class="form-label" for="sDirMemberFlag"><?= gettext('Member Flag') ?></label>
        <input type="text" class="form-control" name="sDirMemberFlag" id="sDirMemberFlag" value=" *" maxlength="20" data-preset-default=" *">
        <div class="form-text"><?= gettext('Appended after names of people classified as Member. Leave blank to hide.') ?></div>
      </div>

      <div class="mb-3">
        <label class="form-label"><?= gettext('Page Layout') ?>:</label>
        <div class="form-check">
          <input class="form-check-input" type="radio" name="sDirLayout" value="pages" id="sDirLayoutPages" checked>
          <label class="form-check-label" for="sDirLayoutPages"><?= gettext('Single Pages') ?></label>
          <div class="form-text"><?= gettext('One directory page per sheet, portrait.') ?></div>
        </div>
        <div class="form-check">
          <input class="form-check-input" type="radio" name="sDirLayout" value="booklet" id="sDirLayoutBooklet">
          <label class="form-check-label" for="sDirLayoutBooklet"><?= gettext('Folded Booklet') ?></label>
          <div class="form-text"><?= gettext('Two half-size pages side by side on each landscape sheet, in booklet order. Print double-sided with "flip on short edge", then fold the stack in half. Columns are counted per half page.') ?></div>
        </div>
      </div>

      <div class="row g-3 mb-3">
        <div class="col-md-4">
          <label class="form-label"><?= gettext('Columns per Page') ?>:</label>
          <div class="d-flex gap-3">
            <?php foreach ([1, 2, 3] as $val) : ?>
              <div class="form-check">
                <input class="form-check-input" type="radio" name="NumCols" value="<?= $val ?>" id="NumCols<?= $val ?>" <?= $val === 2 ? 'checked' : '' ?>>
                <label class="form-check-label" for="NumCols<?= $val ?>"><?= $val ?></label>
              </div>
            <?php endforeach; ?>
          </div>
        </div>

        <div class="col-md-4">
          <label class="form-label"><?= gettext('Paper Size') ?>:</label>
          <div class="d-flex gap-3">
            <?php foreach (['letter' => gettext('Letter (8.5x11)'), 'legal' => gettext('Legal (8.5x14)'), 'a4' => gettext('A4')] as $val => $label) : ?>
              <div class="form-check">
                <input class="form-check-input" type="radio" name="PageSize" value="<?= $val ?>" id="PageSize<?= $val ?>" <?= $val === 'letter' ? 'checked' : '' ?>>
                <label class="form-check-label" for="PageSize<?= $val ?>"><?= InputUtils::escapeHTML($label) ?></label>
              </div>
            <?php endforeach; ?>
          </div>
        </div>

        <div class="col-md-4">
          <label class="form-label"><?= gettext('Font Size') ?>:</label>
          <div class="d-flex flex-wrap gap-2">
            <?php foreach ([6, 8, 10, 12, 14, 16] as $fsize) : ?>
              <div class="form-check form-check-inline">
                <input class="form-check-input" type="radio" name="FSize" value="<?= $fsize ?>" id="FSize<?= $fsize ?>" <?= $fsize === 10 ? 'checked' : '' ?>>
                <label class="form-check-label" for="FSize<?= $fsize ?>"><?= $fsize ?></label>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
      </div>

      <div class="mb-3">
        <label class="form-label fw-bold"><?= gettext('Title page') ?>:</label>
        <div class="row g-3">
          <div class="col-12">
            <div class="form-check">
              <input class="form-check-input" type="checkbox" name="bDirUseTitlePage" value="1" id="bDirUseTitlePage">
              <label class="form-check-label" for="bDirUseTitlePage"><?= gettext('Use Title Page') ?></label>
            </div>
          </div>
          <?php
          $titleFields = [
              'sChurchName'    => gettext('Church Name'),
              'sChurchAddress' => gettext('Address'),
              'sChurchCity'    => gettext('City'),
              'sChurchState'   => gettext('State'),
              'sChurchZip'     => gettext('ZIP Code'),
              'sChurchPhone'   => gettext('Phone'),
          ];
          foreach ($titleFields as $key => $label) : ?>
            <div class="col-md-6">
              <label class="form-label" for="<?= $key ?>"><?= $label ?></label>
              <input type="text" class="form-control" name="<?= $key ?>" id="<?= $key ?>" value="<?= SystemConfig::getValueForAttr($key) ?>">
            </div>
          <?php endforeach; ?>
          <div class="col-12">
            <label class="form-label" for="sDirectoryDisclaimer"><?= gettext('Disclaimer') ?></label>
            <textarea class="form-control" name="sDirectoryDisclaimer" id="sDirectoryDisclaimer" rows="4"><?= SystemConfig::getValueForHtml('sDirectoryDisclaimer1') . ' ' . SystemConfig::getValueForHtml('sDirectoryDisclaimer2') ?></textarea>
          </div>
        </div>
      </div>

<?php if ($cartDirectory) {
    echo '<input type="hidden" name="cartdir" value="M">';
} ?>

      <div class="d-flex gap-2 mt-3">
        <input type="submit" class="btn btn-primary" name="Submit" value="<?= gettext('Create Directory') ?>">
        <a class="btn btn-outline-secondary" id="resetDirectoryOptions" href="<?= InputUtils::escapeAttribute($resetOptionsHref) ?>"><?= gettext('Reset Options') ?></a>
        <a class="btn btn-secondary" href="<?= InputUtils::escapeAttribute(SystemURLs::getRootPath() . '/people/dashboard') ?>"><?= gettext('Cancel') ?></a>
      </div>
    </form>
  </div>
</div>
<script src="<?= SystemURLs::assetVersioned('/skin/v2/people-directory-report.min.js') ?>" nonce="<?= SystemURLs::getCSPNonce() ?>"></script>
<?php require SystemURLs::getDocumentRoot() . '/Include/Footer.php'; ?>
