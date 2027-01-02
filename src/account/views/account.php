<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\Authentication\SignInThrottle;
use ChurchCRM\dto\LocaleInfo;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\DashboardLandingService;
use ChurchCRM\Service\FirstWalkService;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\Utils\TablePageSize;
use ChurchCRM\view\PageHeader;

$sPageTitle = gettext("Settings");
$sPageSubtitle = $user->getFullName();
$isOwnProfile = (AuthenticationManager::getCurrentUser()->getId() === $user->getId());
// Use distinct variable names so Header.php's reassignment of $personId,
// $avatarApiUrl, $hasUploadedPhoto, and $photo (always reads the logged-in
// user's values) cannot clobber the viewed user's values. Same pattern as
// $viewedUserLocaleInfo used for the locale identity-leak fix.
$viewedPersonId = $user->getPersonId();
$firstName = $user->getPerson() ? $user->getPerson()->getFirstName() : '';
$accountLabel = $isOwnProfile
    ? gettext('My Account')
    : ($firstName !== '' ? sprintf(gettext("%s's Account"), $firstName) : gettext('Account'));
if (AuthenticationManager::getCurrentUser()->isAdmin()) {
    $sPageHeaderButtons = PageHeader::buttons([
        ['label' => gettext('User List'), 'url' => '/admin/system/users', 'icon' => 'fa-users'],
        ['label' => gettext('Edit'), 'url' => '/admin/system/users/' . $viewedPersonId . '/edit', 'icon' => 'fa-pencil'],
    ]);
}
// Use a distinct variable so Header.php's reassignment of $localeInfo
// (which always reads the logged-in user's locale) cannot clobber this.
$viewedUserLocaleInfo = new LocaleInfo(SystemConfig::getValue('sLanguage'), $user->getSetting('ui.locale'));

// Read user settings server-side so controls are pre-populated without JS API calls
$_userThemeMode = $user->getThemeMode(); // 'auto' | 'default' | 'dark'
$_userPrimary = $user->getSettingValue('ui.theme.primary');
$_userTableSize = $user->getSettingValue('ui.table.size');
$_dashboardTabs = DashboardLandingService::tabsFor($user);
$_userLanding = DashboardLandingService::keyFor($user);
$_peopleDays = (string) $user->getSettingValue('ui.dashboard.people.days') ?: '30';
$_financeRange = (string) $user->getSettingValue('ui.dashboard.finance.range') ?: 'fy';
$_sidebarFolded = (string) $user->getSettingValue('ui.sidebar.folded') === '1';

require SystemURLs::getDocumentRoot() . '/Include/Header.php';
?>

<div class="card">
  <div class="row g-0">
    <!-- Left nav tabs -->
    <div class="col-12 col-md-3 d-md-block border-end">
      <div class="card-body">
        <div class="list-group list-group-transparent" id="settingsNav">
          <a href="#tab-account" class="list-group-item list-group-item-action d-flex align-items-center active" data-bs-toggle="list">
            <i class="fa-solid fa-user me-2"></i><?= InputUtils::escapeHTML($accountLabel) ?>
          </a>
          <a href="#tab-appearance" class="list-group-item list-group-item-action d-flex align-items-center" data-bs-toggle="list">
            <i class="fa-solid fa-palette me-2"></i><?= gettext("Appearance") ?>
          </a>
          <a href="#tab-calendar" class="list-group-item list-group-item-action d-flex align-items-center" data-bs-toggle="list">
            <i class="fa-solid fa-calendar me-2"></i><?= gettext("Calendar") ?>
          </a>
          <a href="#tab-localization" class="list-group-item list-group-item-action d-flex align-items-center" data-bs-toggle="list">
            <i class="fa-solid fa-language me-2"></i><?= gettext("Localization") ?>
          </a>
          <a href="#tab-api" class="list-group-item list-group-item-action d-flex align-items-center" data-bs-toggle="list">
            <i class="fa-solid fa-cube me-2"></i><?= gettext("API Access") ?>
          </a>
          <a href="#tab-permissions" class="list-group-item list-group-item-action d-flex align-items-center" data-bs-toggle="list">
            <i class="fa-solid fa-shield-halved me-2"></i><?= gettext("Permissions") ?>
          </a>
        </div>
      </div>
    </div>

    <!-- Right content panes -->
    <div class="col-12 col-md-9">
      <div class="card-body">
        <div class="tab-content">

          <!-- =============== MY ACCOUNT =============== -->
          <div class="tab-pane active show" id="tab-account">
            <h3 class="card-title"><?= InputUtils::escapeHTML($accountLabel) ?></h3>
            <p class="text-body-secondary"><?= gettext("Profile and security") ?></p>

            <?php
            $isLocked       = $user->isLocked();
            $mustChange     = $user->getNeedPasswordChange();
            $failedLogins   = $user->getFailedLogins();
            $maxFailedLogins = SignInThrottle::maxFailedLogins();
            ?>
            <?php $signInBlockedLabel = $user->getSignInBlockedLabel(); ?>
            <?php if ($signInBlockedLabel !== null): ?>
            <div class="alert alert-secondary d-flex align-items-center mb-3" role="alert" data-cy="sign-in-blocked-alert">
              <i class="fa-solid fa-user-slash me-2 flex-shrink-0 fs-3"></i>
              <div>
                <strong><?= InputUtils::escapeHTML($signInBlockedLabel) ?></strong>
                <div class="small"><?= gettext("Sign-in, sessions and the API key are blocked until this is resolved on the linked person's record.") ?></div>
              </div>
            </div>
            <?php endif; ?>
            <?php if ($isLocked): ?>
            <div class="alert alert-danger d-flex align-items-center mb-3" role="alert">
              <i class="fa-solid fa-lock me-2 flex-shrink-0 fs-3"></i>
              <div>
                <strong><?= gettext('Account Locked') ?></strong>
                <div class="small"><?= gettext('This account is locked because of too many failed login attempts.') ?></div>
                <div class="small" data-cy="lockout-minutes-left"><?= sprintf(gettext('Minutes until it unlocks by itself: %d'), SignInThrottle::minutesUntilUnlock($user)) ?></div>
              </div>
            </div>
            <?php endif; ?>
            <?php if ($mustChange): ?>
            <div class="alert alert-warning d-flex align-items-center mb-3" role="alert">
              <i class="fa-solid fa-key me-2 flex-shrink-0 fs-3"></i>
              <div>
                <strong><?= gettext('Password Change Required') ?></strong>
                <div class="small"><?= gettext('This user must set a new password the next time they sign in.') ?></div>
              </div>
            </div>
            <?php endif; ?>

            <!-- Profile -->
            <div class="row mb-4">
              <div class="col-sm-3 text-center">
                <img id="userAvatar"
                     data-image-entity-type="person"
                     data-image-entity-id="<?= $viewedPersonId ?>"
                     class="avatar avatar-xl rounded-circle mb-2"
                     alt="<?= InputUtils::escapeAttribute($user->getFullName()) ?>">
                <div>
                  <button id="uploadPhotoBtn" class="btn btn-sm btn-outline-primary">
                    <i class="fa-solid fa-camera me-1"></i><?= gettext("Change Photo") ?>
                  </button>
                </div>
              </div>
              <div class="col-sm-9">
                <?php $canEditUserPerson = AuthenticationManager::getCurrentUser()->isEditRecordsEnabled(); ?>
                <div class="row mb-2">
                  <div class="col-sm-4 text-body-secondary"><?= gettext("Username") ?></div>
                  <div class="col-sm-8"><?= InputUtils::escapeHTML($user->getUserName()) ?></div>
                </div>
                <div class="row mb-2">
                  <div class="col-sm-4 text-body-secondary"><?= gettext("Name") ?></div>
                  <div class="col-sm-8">
                    <?= InputUtils::escapeHTML($user->getFullName()) ?>
                    <?php if ($canEditUserPerson): ?>
                    <a href="<?= SystemURLs::getRootPath() ?>/people/person/<?= $viewedPersonId ?>/edit" class="ms-2 text-body-secondary small" title="<?= gettext("Edit") ?>"><i class="fa-solid fa-pencil"></i></a>
                    <?php endif; ?>
                  </div>
                </div>
                <div class="row mb-2">
                  <div class="col-sm-4 text-body-secondary"><?= gettext("Email") ?></div>
                  <div class="col-sm-8">
                    <?= InputUtils::escapeHTML($user->getEmail() ?? '') ?: '<span class="text-body-secondary">' . gettext("Not set") . '</span>' ?>
                    <?php if ($canEditUserPerson): ?>
                    <a href="<?= SystemURLs::getRootPath() ?>/people/person/<?= $viewedPersonId ?>/edit" class="ms-2 text-body-secondary small" title="<?= gettext("Edit") ?>"><i class="fa-solid fa-pencil"></i></a>
                    <?php endif; ?>
                  </div>
                </div>
              </div>
            </div>

            <hr>

            <h4 class="mb-3"><?= gettext("Security") ?></h4>
            <div class="row mb-2">
              <div class="col-sm-3 text-body-secondary"><?= gettext("Two-Factor Authentication") ?></div>
              <div class="col-sm-9">
                <?php if ($user->is2FactorAuthEnabled()): ?>
                <span class="badge bg-success-lt text-success"><i class="fa-solid fa-circle-check me-1"></i><?= gettext("Active") ?></span>
                <?php else: ?>
                <span class="badge bg-secondary-lt text-secondary"><i class="fa-solid fa-shield-halved me-1"></i><?= gettext("Inactive") ?></span>
                <?php endif; ?>
              </div>
            </div>
            <div class="row mb-2">
              <div class="col-sm-3 text-body-secondary"><?= gettext('Account status') ?></div>
              <div class="col-sm-9">
                <?php if ($isLocked): ?>
                <span class="badge bg-danger-lt text-danger"><i class="fa-solid fa-lock me-1"></i><?= gettext('Locked') ?></span>
                <?php else: ?>
                <span class="badge bg-success-lt text-success"><i class="fa-solid fa-lock-open me-1"></i><?= gettext('Active') ?></span>
                <?php endif; ?>
              </div>
            </div>
            <div class="row mb-2">
              <div class="col-sm-3 text-body-secondary"><?= gettext('Password status') ?></div>
              <div class="col-sm-9">
                <?php if ($mustChange): ?>
                <span class="badge bg-warning-lt text-warning"><i class="fa-solid fa-key me-1"></i><?= gettext('Change required') ?></span>
                <?php else: ?>
                <span class="badge bg-success-lt text-success"><i class="fa-solid fa-check me-1"></i><?= gettext('OK') ?></span>
                <?php endif; ?>
              </div>
            </div>
            <div class="row mb-2">
              <div class="col-sm-3 text-body-secondary"><?= gettext('Failed login attempts') ?></div>
              <div class="col-sm-9">
                <?php if ($failedLogins > 0): ?>
                <span class="badge <?= $isLocked ? 'bg-danger-lt text-danger' : 'bg-warning-lt text-warning' ?>"><?= InputUtils::escapeHTML($failedLogins) ?><?php if ($maxFailedLogins > 0): ?>&nbsp;/&nbsp;<?= InputUtils::escapeHTML($maxFailedLogins) ?><?php endif; ?></span>
                <?php else: ?>
                <span class="text-body-secondary"><?= gettext('None') ?></span>
                <?php endif; ?>
              </div>
            </div>
            <div class="row mb-2">
              <div class="col-sm-3 text-body-secondary"><?= gettext('Last Login') ?></div>
              <div class="col-sm-9"><?= InputUtils::escapeHTML($user->getLastLogin(SystemConfig::getValue('sDateTimeFormat')) ?: gettext('Never')) ?></div>
            </div>
            <?php if ($isOwnProfile): ?>
            <div class="row mb-3 mt-3">
              <div class="col-sm-9 offset-sm-3">
                <a href="<?= SystemURLs::getRootPath() ?>/account/password" class="btn btn-outline-primary me-2">
                  <i class="fa-solid fa-key me-1"></i><?= gettext("Change Password") ?>
                </a>
                <a href="<?= SystemURLs::getRootPath() ?>/account/2fa" class="btn btn-outline-primary">
                  <i class="fa-solid fa-shield me-1"></i><?= gettext("Manage 2FA") ?>
                </a>
              </div>
            </div>
            <hr>
            <h4 class="mb-3"><?= gettext('Welcome tour') ?></h4>
            <div class="row mb-3"
                 data-save-url="<?= InputUtils::escapeAttribute(SystemURLs::getRootPath() . '/api/user/' . (int) $user->getId() . '/setting/' . FirstWalkService::SETTING) ?>"
                 data-error-message="<?= InputUtils::escapeAttribute(gettext('Your progress was not saved. Try again.')) ?>">
              <div class="col-sm-3 text-body-secondary"><?= gettext('A short walk through the menu.') ?></div>
              <div class="col-sm-9">
                <button type="button" class="btn btn-outline-primary js-first-walk-restart" id="firstWalkRestart"
                        data-next="<?= InputUtils::escapeAttribute(DashboardLandingService::urlFor($user)) ?>">
                  <i class="fa-solid fa-signs-post me-1"></i><?= gettext('Show the tour again') ?>
                </button>
              </div>
            </div>
            <?php endif; ?>
          </div>

          <!-- =============== APPEARANCE =============== -->
          <div class="tab-pane" id="tab-appearance">
            <h3 class="card-title"><?= gettext("Appearance") ?></h3>
            <p class="text-body-secondary"><?= gettext("Customize the look and feel of the application") ?></p>

            <!-- Theme Mode -->
            <div class="row mb-4">
              <label class="col-sm-3 col-form-label"><?= gettext("Theme Mode") ?></label>
              <div class="col-sm-9">
                <div class="form-selectgroup">
                  <label class="form-selectgroup-item">
                    <input type="radio" name="themeMode" value="auto" class="form-selectgroup-input" id="themeModeAuto"<?= $_userThemeMode === 'auto' ? ' checked' : '' ?>>
                    <span class="form-selectgroup-label">
                      <i class="fa-solid fa-desktop me-1"></i><?= gettext("Auto") ?>
                    </span>
                  </label>
                  <label class="form-selectgroup-item">
                    <input type="radio" name="themeMode" value="default" class="form-selectgroup-input" id="themeModeLight"<?= $_userThemeMode === 'default' ? ' checked' : '' ?>>
                    <span class="form-selectgroup-label">
                      <i class="fa-solid fa-sun me-1"></i><?= gettext("Light") ?>
                    </span>
                  </label>
                  <label class="form-selectgroup-item">
                    <input type="radio" name="themeMode" value="dark" class="form-selectgroup-input" id="themeModeDark"<?= $_userThemeMode === 'dark' ? ' checked' : '' ?>>
                    <span class="form-selectgroup-label">
                      <i class="fa-solid fa-moon me-1"></i><?= gettext("Dark") ?>
                    </span>
                  </label>
                </div>
                <small class="form-text"><?= gettext("Auto follows your OS or browser setting; Light and Dark override it") ?></small>
              </div>
            </div>

            <!-- Primary Color -->
            <div class="row mb-4">
              <label class="col-sm-3 col-form-label"><?= gettext("Primary Color") ?></label>
              <div class="col-sm-9">
                <div class="d-flex flex-wrap gap-2" id="primaryColorPicker">
                  <?php
                  $colors = [
                      '' => ['label' => gettext('Default'), 'hex' => '#066fd1'],
                      'blue' => ['label' => gettext('Blue'), 'hex' => '#066fd1'],
                      'azure' => ['label' => gettext('Azure'), 'hex' => '#4299e1'],
                      'indigo' => ['label' => gettext('Indigo'), 'hex' => '#4263eb'],
                      'purple' => ['label' => gettext('Purple'), 'hex' => '#ae3ec9'],
                      'pink' => ['label' => gettext('Pink'), 'hex' => '#d6336c'],
                      'red' => ['label' => gettext('Red'), 'hex' => '#d63939'],
                      'orange' => ['label' => gettext('Orange'), 'hex' => '#f76707'],
                      'yellow' => ['label' => gettext('Yellow'), 'hex' => '#f59f00'],
                      'lime' => ['label' => gettext('Lime'), 'hex' => '#74b816'],
                      'green' => ['label' => gettext('Green'), 'hex' => '#2fb344'],
                      'teal' => ['label' => gettext('Teal'), 'hex' => '#0ca678'],
                      'cyan' => ['label' => gettext('Cyan'), 'hex' => '#17a2b8'],
                  ];
                  foreach ($colors as $value => $info):
                  ?>
                  <button type="button" class="btn-color-swatch rounded-circle<?= $value === $_userPrimary ? ' active' : '' ?>" data-color="<?= $value ?>" style="background-color: <?= $info['hex'] ?>;" title="<?= $info['label'] ?>" aria-label="<?= $info['label'] ?>"></button>
                  <?php endforeach; ?>
                </div>
                <small class="form-text"><?= gettext("Set the accent color used for buttons, links, and active elements") ?></small>
              </div>
            </div>

            <hr>

            <!-- Dashboards -->
            <h4 class="mb-3"><?= gettext("Dashboard") ?></h4>
            <div class="row mb-3">
              <label class="col-sm-3 col-form-label" for="settingLanding"><?= gettext("Main dashboard") ?></label>
              <div class="col-sm-9">
                <select id="settingLanding" class="form-select" data-user-setting="ui.landing">
                  <?php foreach ($_dashboardTabs as $key => [$path, $label]) : ?>
                    <option value="<?= $key ?>"<?= $_userLanding === $key ? ' selected' : '' ?>><?= InputUtils::escapeHTML($label) ?></option>
                  <?php endforeach; ?>
                </select>
                <small class="form-text"><?= gettext("The dashboard you open on after signing in") ?></small>
              </div>
            </div>
            <div class="row mb-3">
              <label class="col-sm-3 col-form-label" for="settingPeopleDays"><?= gettext("People") ?></label>
              <div class="col-sm-9">
                <select id="settingPeopleDays" class="form-select" data-user-setting="ui.dashboard.people.days">
                  <?php foreach (['7' => gettext('7 days'), '14' => gettext('14 days'), '30' => gettext('30 days'), '60' => gettext('60 days'), '90' => gettext('90 days'), '180' => gettext('6 months')] as $value => $label) : ?>
                    <option value="<?= $value ?>"<?= $_peopleDays === (string) $value ? ' selected' : '' ?>><?= InputUtils::escapeHTML($label) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
            </div>
            <?php if ($user->isFinanceEnabled()) : ?>
            <div class="row mb-3">
              <label class="col-sm-3 col-form-label" for="settingFinanceRange"><?= gettext("Finance") ?></label>
              <div class="col-sm-9">
                <select id="settingFinanceRange" class="form-select" data-user-setting="ui.dashboard.finance.range">
                  <?php foreach (['days:30' => gettext('30 days'), 'days:90' => gettext('90 days'), 'days:365' => gettext('12 months'), 'fy' => gettext('Current Fiscal Year'), 'all' => gettext('All Time')] as $value => $label) : ?>
                    <option value="<?= $value ?>"<?= $_financeRange === $value ? ' selected' : '' ?>><?= InputUtils::escapeHTML($label) ?></option>
                  <?php endforeach; ?>
                </select>
                <small class="form-text"><?= gettext("Opens the Finance dashboard on this range. Pick a past fiscal year on the dashboard itself.") ?></small>
              </div>
            </div>
            <?php endif; ?>

            <hr>

            <!-- Navigation -->
            <h4 class="mb-3"><?= gettext("Navigation") ?></h4>
            <div class="row mb-3">
              <div class="col-sm-9 offset-sm-3">
                <label class="form-check form-switch">
                  <input class="form-check-input" type="checkbox" id="settingSidebarFolded" data-user-setting="ui.sidebar.folded" data-on="1" data-off="0"<?= $_sidebarFolded ? ' checked' : '' ?>>
                  <span class="form-check-label"><?= gettext("Collapse the sidebar to icons") ?></span>
                </label>
              </div>
            </div>

            <hr>

            <!-- Tables -->
            <h4 class="mb-3"><?= gettext("Tables") ?></h4>
            <div class="row mb-3">
              <label class="col-sm-3 col-form-label" for="tablePageLength"><?= gettext("Rows per page") ?></label>
              <div class="col-sm-9">
                <?php $tableVal = TablePageSize::normalize($_userTableSize); ?>
                <select id="tablePageLength" class="form-select">
                  <?php
                  // Keep in step with webpack/common/page-lengths.ts.
                  $tableSizes = [5, 10, 15, 25, 50, 100, 250];
                  if ($tableVal > 0 && !in_array($tableVal, $tableSizes, true)) {
                      $tableSizes[] = $tableVal;
                      sort($tableSizes);
                  }
                  foreach ($tableSizes as $size) : ?>
                  <option value="<?= $size ?>"<?= $tableVal === $size ? ' selected' : '' ?>><?= $size ?></option>
                  <?php endforeach; ?>
                  <option value="-1"<?= $tableVal === TablePageSize::ALL ? ' selected' : '' ?>><?= gettext("All") ?></option>
                </select>
                <small class="form-text"><?= gettext("Rows shown per page in every table and dashboard card. Takes effect on next page load.") ?></small>
              </div>
            </div>
          </div>

          <!-- =============== CALENDAR =============== -->
          <div class="tab-pane" id="tab-calendar">
            <h3 class="card-title"><?= gettext("Calendar") ?></h3>
            <p class="text-body-secondary"><?= gettext("Personal calendar preferences override the system defaults") ?></p>
            <?php
            $calendarSettings = [
                'ui.calendar.view' => ['label' => gettext('Default View'), 'system' => gettext('System default'), 'choices' => ['dayGridMonth' => gettext('Month'), 'timeGridWeek' => gettext('Week'), 'timeGridDay' => gettext('Day'), 'listMonth' => gettext('Agenda')]],
                'ui.calendar.theme' => ['label' => gettext('Calendar Style'), 'system' => gettext('System default'), 'choices' => ['forma' => gettext('Forma'), 'classic' => gettext('Classic'), 'breezy' => gettext('Breezy'), 'monarch' => gettext('Monarch'), 'pulse' => gettext('Pulse')]],
                'ui.calendar.printView' => ['label' => gettext('Print View'), 'system' => gettext('System default'), 'choices' => ['current' => gettext('Current View'), 'dayGridMonth' => gettext('Month'), 'timeGridWeek' => gettext('Week'), 'listMonth' => gettext('Agenda')]],
                'ui.calendar.printStyle' => ['label' => gettext('Print Layout'), 'system' => gettext('System default'), 'choices' => ['standard' => gettext('Standard'), 'compact' => gettext('Compact')]],
            ];
            foreach ($calendarSettings as $settingName => $setting):
                $currentValue = $user->getSettingValue($settingName);
                $id = 'setting-' . str_replace('.', '-', $settingName);
            ?>
            <div class="row mb-3">
              <label class="col-sm-3 col-form-label" for="<?= $id ?>"><?= InputUtils::escapeHTML($setting['label']) ?></label>
              <div class="col-sm-9">
                <select id="<?= $id ?>" class="form-select" data-user-setting="<?= $settingName ?>">
                  <option value=""<?= $currentValue === '' ? ' selected' : '' ?>><?= InputUtils::escapeHTML($setting['system']) ?></option>
                  <?php foreach ($setting['choices'] as $value => $label): ?>
                  <option value="<?= $value ?>"<?= $currentValue === $value ? ' selected' : '' ?>><?= InputUtils::escapeHTML($label) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
            </div>
            <?php endforeach; ?>
          </div>

          <!-- =============== LOCALIZATION =============== -->
          <div class="tab-pane" id="tab-localization">
            <h3 class="card-title"><?= gettext("Localization") ?></h3>
            <p class="text-body-secondary"><?= gettext("Language and regional settings") ?></p>

            <div class="row mb-3">
              <label class="col-sm-3 col-form-label" for="user-locale-setting"><?= gettext("Language") ?></label>
              <div class="col-sm-9">
                <select id="user-locale-setting" class="form-select">
                </select>
                <small class="form-text"><?= gettext("Override the system default locale") ?>: <strong><?= $viewedUserLocaleInfo->getSystemLocale() ?></strong></small>
              </div>
            </div>

            <?php if ($viewedUserLocaleInfo->shouldShowTranslationPercentage()): ?>
            <div class="row mb-3">
              <label class="col-sm-3 col-form-label"><?= gettext("Translation Progress") ?></label>
              <div class="col-sm-9">
                <div class="progress mb-2 user-translation-progress">
                  <div class="progress-bar bg-<?= $viewedUserLocaleInfo->getTranslationPercentage() >= 90 ? 'success' : ($viewedUserLocaleInfo->getTranslationPercentage() >= 50 ? 'warning' : 'danger') ?>"
                       role="progressbar"
                       style="width: <?= $viewedUserLocaleInfo->getTranslationPercentage() ?>%"
                       aria-valuenow="<?= $viewedUserLocaleInfo->getTranslationPercentage() ?>"
                       aria-valuemin="0"
                       aria-valuemax="100">
                    <?= $viewedUserLocaleInfo->getTranslationPercentage() ?>%
                  </div>
                </div>
                <small class="form-text"><?= gettext("Percentage of strings translated for your current language") ?></small>
              </div>
            </div>
            <?php endif; ?>

            <hr>

            <h4 class="mb-3"><?= gettext("Help Improve Translations") ?></h4>
            <div class="alert alert-info">
              <div class="d-flex">
                <div><i class="fa-solid fa-circle-info me-2 mt-1"></i></div>
                <div>
                  <h4 class="alert-title"><?= gettext("Missing or incorrect translations?") ?></h4>
                  <p class="mb-2"><?= gettext("ChurchCRM translations are managed in the ChurchCRM GitHub repository. You can help by") ?>:</p>
                  <ul class="mb-2">
                    <li><?= gettext("Fixing incorrect or awkward translations in your language") ?></li>
                    <li><?= gettext("Translating missing strings to improve coverage") ?></li>
                    <li><?= gettext("Suggesting better phrasing for existing translations") ?></li>
                  </ul>
                  <a href="https://github.com/ChurchCRM/CRM" target="_blank" rel="noopener noreferrer" class="btn btn-outline-info btn-sm">
                    <i class="fa-solid fa-arrow-up-right-from-square me-1"></i><?= gettext("Help Translate on GitHub") ?>
                  </a>
                </div>
              </div>
            </div>

            <div class="alert alert-warning">
              <div class="d-flex">
                <div><i class="fa-solid fa-triangle-exclamation me-2 mt-1"></i></div>
                <div>
                  <h4 class="alert-title"><?= gettext("Found a bug with translations?") ?></h4>
                  <p class="mb-0"><?= gettext("If you notice garbled characters, HTML entities appearing as text, or translations that break page layout, please report the issue on GitHub so it can be fixed for everyone.") ?></p>
                </div>
              </div>
            </div>
          </div>

          <!-- =============== API ACCESS =============== -->
          <div class="tab-pane" id="tab-api">
            <h3 class="card-title"><?= gettext("API Access") ?></h3>
            <p class="text-body-secondary"><?= gettext("Manage your API key for external integrations") ?></p>

            <?php
            $hasApiKey = $user->getApiKeyPrefix() !== null && $user->getApiKeyPrefix() !== '';
            $apiKeyExpired = $hasApiKey && $user->isApiKeyExpired();
            $apiKeyExpiresDate = $user->getApiKeyExpiresAt('Y-m-d');
            $apiKeyExpiresDisplay = $hasApiKey
                ? ($user->getApiKeyExpiresAt(SystemConfig::getValue('sDatePickerFormat')) ?: gettext('Never'))
                : '—';
            $apiKeyLastUsedDisplay = $user->getApiKeyLastUsedAt(SystemConfig::getValue('sDateTimeFormat')) ?: gettext('Never');
            ?>

            <div class="row mb-3">
              <label class="col-sm-3 col-form-label" for="apiKey"><?= gettext("API Key") ?></label>
              <div class="col-sm-9">
                <div class="input-group">
                  <input id="apiKey" type="text" class="form-control font-monospace" value="<?= InputUtils::escapeAttribute($hasApiKey ? $user->getApiKeyPrefix() . '…' : gettext('No API key')) ?>" readonly>
                  <button id="regenApiKey" class="btn btn-warning" type="button" title="<?= gettext("Regenerate") ?>">
                    <i class="fa-solid fa-arrows-rotate me-1"></i><?= gettext("Regenerate") ?>
                  </button>
                  <button id="revokeApiKey" class="btn btn-outline-danger" type="button"<?= $hasApiKey ? '' : ' disabled' ?>>
                    <i class="fa-solid fa-ban me-1"></i><?= gettext("Revoke") ?>
                  </button>
                </div>
                <small class="form-text"><?= gettext("Use this key to authenticate API requests. Regenerating will invalidate the current key.") ?> <?= gettext("The full key is shown only once, when it is generated.") ?></small>
              </div>
            </div>

            <div class="row mb-3">
              <label class="col-sm-3 col-form-label" for="apiKeyExpiresAt"><?= gettext("Expiry Date") ?></label>
              <div class="col-sm-9">
                <input id="apiKeyExpiresAt" type="date" class="form-control" min="<?= InputUtils::escapeAttribute(DateTimeUtils::getTodayDate()) ?>" value="<?= InputUtils::escapeAttribute($apiKeyExpiresDate ?? '') ?>">
                <small class="form-text"><?= gettext("Optional. Leave blank for a key that does not expire. Applied when you click Regenerate.") ?></small>
              </div>
            </div>

            <div class="row mb-2">
              <div class="col-sm-3 text-body-secondary"><?= gettext("Expires") ?></div>
              <div class="col-sm-9">
                <span id="apiKeyExpiryStatus"><?= InputUtils::escapeHTML($apiKeyExpiresDisplay) ?></span>
                <?php if ($apiKeyExpired): ?>
                <span class="badge bg-danger-lt text-danger ms-2" data-cy="api-key-expired-badge"><?= gettext("Expired") ?></span>
                <?php endif; ?>
              </div>
            </div>

            <div class="row mb-3">
              <div class="col-sm-3 text-body-secondary"><?= gettext("Last used") ?></div>
              <div class="col-sm-9" id="apiKeyLastUsed"><?= InputUtils::escapeHTML($apiKeyLastUsedDisplay) ?></div>
            </div>

            <hr>

            <h4 class="mb-3"><?= gettext("Usage") ?></h4>
            <p class="text-body-secondary"><?= gettext("Include your API key in requests using the x-api-key header") ?>:</p>
            <pre class="p-3 rounded"><code>curl -H "x-api-key: <?= InputUtils::escapeHTML($user->getApiKeyPrefix() ?? '') ?>..." \
     <?= SystemURLs::getURL() ?>/api/person/1</code></pre>
          </div>

          <!-- =============== PERMISSIONS =============== -->
          <div class="tab-pane" id="tab-permissions" data-cy="permissions-tab">
            <h3 class="card-title"><?= gettext("Permissions") ?></h3>
            <p class="text-body-secondary"><?= gettext("What this account can do right now (read-only)") ?></p>

            <?php if ($user->isAdmin()): ?>
            <div class="mb-3">
              <span class="badge bg-warning-lt text-warning px-3 py-2">
                <i class="fa-solid fa-circle-check me-2"></i><?= gettext("Administrator") ?>
              </span>
              <p class="text-body-secondary small mt-2 mb-0"><?= gettext("Administrators have every permission while its feature is turned on.") ?></p>
            </div>
            <?php endif; ?>

            <div class="border rounded mb-3">
              <div class="px-3 py-2 border-bottom bg-surface-secondary">
                <strong><?= gettext("View people and families") ?></strong>
              </div>
              <div class="row align-items-center px-3 py-2">
                <div class="col-sm-6"><?= gettext("View") ?></div>
                <div class="col-sm-6 d-flex flex-wrap gap-1">
                  <span class="badge bg-success-lt text-success"><i class="fa-solid fa-check me-1"></i><?= gettext("Yes") ?></span>
                  <span class="badge bg-secondary-lt text-secondary"><i class="fa-solid fa-lock me-1"></i><?= gettext("Always granted") ?></span>
                </div>
              </div>
            </div>

            <?php foreach ($permissionGroups as $permissionGroup): ?>
            <div class="border rounded mb-3">
              <div class="px-3 py-2 border-bottom bg-surface-secondary">
                <strong><?= InputUtils::escapeHTML($permissionGroup['group']) ?></strong>
              </div>
              <?php foreach ($permissionGroup['rows'] as $rowIndex => $permission): ?>
              <div class="row align-items-center px-3 py-2<?= $rowIndex > 0 ? ' border-top' : '' ?>" data-cy="permission-row" data-granted="<?= $permission['granted'] ? 'true' : 'false' ?>">
                <div class="col-sm-6" data-cy="permission-label"><?= InputUtils::escapeHTML($permission['label']) ?></div>
                <div class="col-sm-6">
                  <?php if ($permission['granted']): ?>
                  <span class="badge bg-success-lt text-success"><i class="fa-solid fa-check me-1"></i><?= gettext("Yes") ?></span>
                  <?php else: ?>
                  <span class="badge bg-secondary-lt text-secondary"><i class="fa-solid fa-xmark me-1"></i><?= gettext("No") ?></span>
                  <?php endif; ?>
                  <?php if ($permission['reason'] !== null): ?>
                  <span class="small text-body-secondary ms-1" data-cy="permission-reason"><?= InputUtils::escapeHTML($permission['reason']) ?></span>
                  <?php endif; ?>
                </div>
              </div>
              <?php endforeach; ?>
            </div>
            <?php endforeach; ?>
          </div>

        </div><!-- /.tab-content -->
      </div>
    </div>
  </div>
</div>

<?php if ($loginAsPersonHistory !== null) : ?>
<div class="mt-3">
  <?php include SystemURLs::getDocumentRoot() . '/people/views/partials/login-as-person-history.php'; ?>
</div>
<?php endif; ?>

<!-- Photo Uploader -->
<link rel="stylesheet" href="<?= SystemURLs::assetVersioned('/skin/v2/photo-uploader.min.css') ?>">
<script src="<?= SystemURLs::assetVersioned('/skin/v2/photo-uploader.min.js') ?>"></script>

<script nonce="<?= SystemURLs::getCSPNonce() ?>">
    window.CRM.viewUserId = <?= $user->getId() ?>;
    window.CRM.viewPersonId = <?= $viewedPersonId ?>;
    window.CRM.viewIsOwnProfile = <?= $isOwnProfile ? 'true' : 'false' ?>;
</script>
<script src="<?= SystemURLs::assetVersioned('/skin/js/user.js') ?>"></script>
<script src="<?= SystemURLs::assetVersioned('/skin/v2/account-api-key.min.js') ?>"></script>
<?php
require SystemURLs::getDocumentRoot() . '/Include/Footer.php';
