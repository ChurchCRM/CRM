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
    || preg_match('#^/(setup|admin/setup|admin/import|admin/system/restore|admin/system/upgrade|account/password|account/2fa)(/|$)#i', $firstWalkPath) === 1;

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
<button type="button" class="btn btn-primary position-fixed shadow d-print-none d-none" id="firstWalkPeek" data-bs-toggle="offcanvas" data-bs-target="#firstWalk" aria-controls="firstWalk">
  <i class="fa-solid fa-circle-question me-2" aria-hidden="true"></i><?= gettext('Quick tour') ?>
  <span class="badge bg-white text-primary ms-2" data-first-walk-count><?= (int) $firstWalk['current'] + 1 ?>/<?= $firstWalkTotal ?></span>
</button>
<div class="offcanvas offcanvas-end d-print-none" tabindex="-1" data-bs-backdrop="false" data-bs-scroll="true" id="firstWalk" aria-labelledby="firstWalkTitle"
     data-step="<?= $firstWalk['current'] ?>"
     data-save-url="<?= InputUtils::escapeAttribute(SystemURLs::getRootPath() . '/api/user/' . (int) $currentUser->getId() . '/setting/' . FirstWalkService::SETTING) ?>"
     data-error-message="<?= InputUtils::escapeAttribute(gettext('Your progress was not saved. Try again.')) ?>">
  <div class="offcanvas-header">
    <h3 class="offcanvas-title" id="firstWalkTitle"><i class="fa-solid fa-circle-question me-2" aria-hidden="true"></i><?= gettext('Quick tour') ?> <span class="badge bg-blue-lt ms-1"><?= gettext('Help') ?></span></h3>
    <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="<?= InputUtils::escapeAttribute(gettext('Close')) ?>"></button>
  </div>
  <div class="progress progress-sm rounded-0">
    <div class="progress-bar" data-first-walk-bar style="width: <?= (int) round(($firstWalk['current'] + 1) / $firstWalkTotal * 100) ?>%"></div>
  </div>
  <div class="offcanvas-body" aria-live="polite">
    <?php foreach ($firstWalk['steps'] as $firstWalkIndex => $firstWalkStep): ?>
    <div data-first-walk-step="<?= $firstWalkIndex ?>" data-url="<?= InputUtils::escapeAttribute($firstWalkStep['url']) ?>"<?= $firstWalkIndex === $firstWalk['current'] ? '' : ' class="d-none"' ?>>
      <div class="text-secondary small mb-1"><?= InputUtils::escapeHTML(sprintf(gettext('Step %1$d of %2$d'), $firstWalkIndex + 1, $firstWalkTotal)) ?></div>
      <h4 class="mb-1"><i class="<?= InputUtils::escapeAttribute($firstWalkStep['icon']) ?> me-2" aria-hidden="true"></i><?= InputUtils::escapeHTML($firstWalkStep['name']) ?></h4>
      <p class="text-secondary mb-0"><?= InputUtils::escapeHTML($firstWalkStep['description']) ?></p>
    </div>
    <?php endforeach; ?>
    <?php if ($firstWalkDemo): $firstWalkIndex = count($firstWalk['steps']); ?>
    <div data-first-walk-step="<?= $firstWalkIndex ?>"<?= $firstWalkIndex === $firstWalk['current'] ? '' : ' class="d-none"' ?>>
      <div class="text-secondary small mb-1"><?= InputUtils::escapeHTML(sprintf(gettext('Step %1$d of %2$d'), $firstWalkIndex + 1, $firstWalkTotal)) ?></div>
      <h4 class="mb-1"><?= gettext('Ready for your church') ?></h4>
      <div class="btn-list">
        <a class="btn btn-outline-primary" target="_blank" rel="noopener" href="<?= InputUtils::escapeAttribute(SystemURLs::attributed('https://docs.churchcrm.io/installation', 'first_walk')) ?>"><?= gettext('Start your own install') ?></a>
        <a class="btn btn-outline-primary" target="_blank" rel="noopener" href="<?= InputUtils::escapeAttribute(SystemURLs::attributed('https://docs.churchcrm.io/user-guide/data-import', 'first_walk')) ?>"><?= gettext('Bring your data over') ?></a>
      </div>
    </div>
    <?php endif; ?>
  </div>
  <div class="offcanvas-body flex-grow-0 border-top text-secondary small">
    <i class="fa-solid fa-book me-1" aria-hidden="true"></i><a href="<?= InputUtils::escapeAttribute(SystemURLs::attributed('https://docs.churchcrm.io/user-guide', 'first_walk')) ?>" target="_blank" rel="noopener"><?= gettext('Read the user guide') ?></a>
    <span class="d-block mt-1"><?= gettext('Reopen this tour any time from the Help menu.') ?></span>
  </div>
  <div class="p-3 border-top d-flex justify-content-between gap-2">
    <button type="button" class="btn btn-ghost-secondary" data-first-walk-end="skipped"><?= gettext('Skip tour') ?></button>
    <button type="button" class="btn btn-outline-secondary ms-auto<?= $firstWalk['current'] === 0 ? ' d-none' : '' ?>" data-first-walk-back><?= gettext('Back') ?></button>
    <button type="button" class="btn btn-primary<?= $firstWalk['current'] === $firstWalkTotal - 1 ? ' d-none' : '' ?>" data-first-walk-next><?= gettext('Next') ?></button>
    <button type="button" class="btn btn-primary<?= $firstWalk['current'] === $firstWalkTotal - 1 ? '' : ' d-none' ?>" data-first-walk-end="finished"><?= gettext('Finish') ?></button>
  </div>
</div>
