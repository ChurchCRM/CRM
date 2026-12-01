<?php

use ChurchCRM\Config\Menu\Menu;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\FirstWalkService;
use ChurchCRM\Service\InstallSetupService;
use ChurchCRM\Utils\InputUtils;

// Included by Header.php, which supplies $currentUser and $setupMode.

$firstWalk = null;
$firstWalkState = (string) $currentUser->getSettingValue(FirstWalkService::SETTING);
// Guided tasks of their own, and the pages a sign-in is held on: the tour waits for an ordinary page.
$firstWalkPath = substr((string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH), strlen(SystemURLs::getRootPath()));
$firstWalkWaits = $setupMode
    || $currentUser->getNeedPasswordChange()
    || $currentUser->getTwoFactorGraceStatus() === 'expired'
    || preg_match('#^/(setup|admin/import|admin/system/restore|admin/system/upgrade|account/password)(/|$)#i', $firstWalkPath) === 1;

if (!$firstWalkWaits && ctype_digit($firstWalkState)) {
    $firstWalkSteps = FirstWalkService::staffSteps(Menu::getMenu() ?? []);
    $firstWalkCurrent = FirstWalkService::currentStep($firstWalkState, count($firstWalkSteps));
    if ($firstWalkCurrent !== null) {
        $firstWalk = ['steps' => $firstWalkSteps, 'current' => $firstWalkCurrent];
    }
}

if ($firstWalk === null) {
    return;
}

$firstWalkDemo = InstallSetupService::isDemoDataLoaded();
$firstWalkTotal = count($firstWalk['steps']) + ($firstWalkDemo ? 1 : 0);
?>
<div class="card mb-3 d-print-none" id="firstWalk"
     data-step="<?= $firstWalk['current'] ?>"
     data-save-url="<?= InputUtils::escapeAttribute(SystemURLs::getRootPath() . '/api/user/' . (int) $currentUser->getId() . '/setting/' . FirstWalkService::SETTING) ?>"
     data-error-message="<?= InputUtils::escapeAttribute(gettext('Your progress was not saved. Try again.')) ?>">
  <div class="progress progress-sm card-progress">
    <div class="progress-bar" data-first-walk-bar style="width: <?= (int) round(($firstWalk['current'] + 1) / $firstWalkTotal * 100) ?>%"></div>
  </div>
  <div class="card-header">
    <h3 class="card-title"><i class="fa-solid fa-signs-post me-2" aria-hidden="true"></i><?= gettext('Welcome to ChurchCRM') ?></h3>
  </div>
  <div class="card-body" aria-live="polite">
    <?php foreach ($firstWalk['steps'] as $firstWalkIndex => $firstWalkStep): ?>
    <div data-first-walk-step="<?= $firstWalkIndex ?>"<?= $firstWalkIndex === $firstWalk['current'] ? '' : ' class="d-none"' ?>>
      <div class="text-secondary small mb-1"><?= InputUtils::escapeHTML(sprintf(gettext('Step %1$d of %2$d'), $firstWalkIndex + 1, $firstWalkTotal)) ?></div>
      <h4 class="mb-1"><i class="<?= InputUtils::escapeAttribute($firstWalkStep['icon']) ?> me-2" aria-hidden="true"></i><?= InputUtils::escapeHTML($firstWalkStep['name']) ?></h4>
      <p class="text-secondary mb-3"><?= InputUtils::escapeHTML($firstWalkStep['description']) ?></p>
      <?php if ($firstWalkStep['url'] !== ''): ?>
      <a class="btn btn-outline-primary" data-first-walk-show href="<?= InputUtils::escapeAttribute($firstWalkStep['url']) ?>">
        <i class="fa-solid fa-arrow-up-right-from-square me-1" aria-hidden="true"></i><?= gettext('Show me') ?>
      </a>
      <?php endif; ?>
    </div>
    <?php endforeach; ?>
    <?php if ($firstWalkDemo): $firstWalkIndex = count($firstWalk['steps']); ?>
    <div data-first-walk-step="<?= $firstWalkIndex ?>"<?= $firstWalkIndex === $firstWalk['current'] ? '' : ' class="d-none"' ?>>
      <div class="text-secondary small mb-1"><?= InputUtils::escapeHTML(sprintf(gettext('Step %1$d of %2$d'), $firstWalkIndex + 1, $firstWalkTotal)) ?></div>
      <h4 class="mb-1"><?= gettext('Ready for your church') ?></h4>
      <p class="text-secondary mb-3"><?= gettext('Everything here is sample data. Start your own install, or bring the data of your church over.') ?></p>
      <div class="btn-list">
        <?php if ($currentUser->isAdmin()): ?>
        <button type="button" class="btn btn-outline-warning js-start-fresh"><?= gettext('Start Fresh') ?></button>
        <a class="btn btn-outline-primary" data-first-walk-exit href="<?= InputUtils::escapeAttribute(SystemURLs::getRootPath() . '/admin/import/csv') ?>"><?= gettext('Bring your data over') ?></a>
        <?php else: ?>
        <a class="btn btn-outline-primary" target="_blank" rel="noopener" href="<?= InputUtils::escapeAttribute(SystemURLs::attributed('https://docs.churchcrm.io/installation', 'first_walk')) ?>"><?= gettext('Start your own install') ?></a>
        <a class="btn btn-outline-primary" target="_blank" rel="noopener" href="<?= InputUtils::escapeAttribute(SystemURLs::attributed('https://docs.churchcrm.io/user-guide/data-import', 'first_walk')) ?>"><?= gettext('Bring your data over') ?></a>
        <?php endif; ?>
      </div>
    </div>
    <?php endif; ?>
  </div>
  <div class="card-footer d-flex justify-content-between gap-2">
    <button type="button" class="btn btn-ghost-secondary" data-first-walk-end="skipped"><?= gettext('Skip') ?></button>
    <button type="button" class="btn btn-primary<?= $firstWalk['current'] === $firstWalkTotal - 1 ? ' d-none' : '' ?>" data-first-walk-next><?= gettext('Next') ?></button>
    <button type="button" class="btn btn-primary<?= $firstWalk['current'] === $firstWalkTotal - 1 ? '' : ' d-none' ?>" data-first-walk-end="finished"><?= gettext('Finish') ?></button>
  </div>
</div>
<script src="<?= SystemURLs::assetVersioned('/skin/v2/first-walk.min.js') ?>"></script>
