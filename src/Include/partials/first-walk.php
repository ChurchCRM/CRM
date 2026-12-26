<?php

use ChurchCRM\Authentication\AuthenticationProviders\LocalAuthentication;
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
    || LocalAuthentication::forcedStepPath($currentUser) !== null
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
$firstWalkUrl = static fn (string $path): string => SystemURLs::getRootPath() . $path;
?>
<div class="card shadow-lg d-none d-md-flex d-print-none" id="firstWalk" data-first-walk-dock role="complementary" aria-labelledby="firstWalkTitle"
     data-step="<?= $firstWalk['current'] ?>"
     data-save-url="<?= InputUtils::escapeAttribute(SystemURLs::getRootPath() . '/api/user/' . (int) $currentUser->getId() . '/setting/' . FirstWalkService::SETTING) ?>"
     data-error-message="<?= InputUtils::escapeAttribute(gettext('Your progress was not saved. Try again.')) ?>">
  <button type="button" class="btn btn-ghost-primary w-100 justify-content-start rounded-bottom-0 border-0" data-first-walk-toggle aria-expanded="true" aria-controls="firstWalkBody">
    <i class="fa-solid fa-signs-post me-2" aria-hidden="true"></i><span id="firstWalkTitle"><?= gettext('Quick tour') ?></span>
    <span class="badge bg-blue-lt ms-2" data-first-walk-count><?= $firstWalk['current'] + 1 ?>/<?= $firstWalkTotal ?></span>
    <i class="fa-solid fa-chevron-down ms-auto first-walk-chevron" aria-hidden="true"></i>
  </button>
  <div class="progress progress-sm rounded-0">
    <div class="progress-bar" data-first-walk-bar style="width: <?= (int) round(($firstWalk['current'] + 1) / $firstWalkTotal * 100) ?>%"></div>
  </div>
  <div id="firstWalkBody">
    <div class="card-body p-3" aria-live="polite">
      <?php foreach ($firstWalk['steps'] as $firstWalkIndex => $firstWalkStep): ?>
      <div data-first-walk-step="<?= $firstWalkIndex ?>" data-url="<?= InputUtils::escapeAttribute($firstWalkStep['url']) ?>"<?= $firstWalkIndex === $firstWalk['current'] ? '' : ' class="d-none"' ?>>
        <h4 class="mb-1"><i class="<?= InputUtils::escapeAttribute($firstWalkStep['icon']) ?> me-2" aria-hidden="true"></i><?= InputUtils::escapeHTML($firstWalkStep['name']) ?></h4>
        <p class="text-secondary small mb-0"><?= InputUtils::escapeHTML($firstWalkStep['description']) ?></p>
      </div>
      <?php endforeach; ?>
      <?php if ($firstWalkDemo): $firstWalkIndex = count($firstWalk['steps']); ?>
      <div data-first-walk-step="<?= $firstWalkIndex ?>" data-url="<?= $currentUser->isAdmin() ? InputUtils::escapeAttribute($firstWalkUrl('/admin/')) : '' ?>"<?= $firstWalkIndex === $firstWalk['current'] ? '' : ' class="d-none"' ?>>
        <h4 class="mb-1"><i class="fa-solid fa-flag-checkered me-2" aria-hidden="true"></i><?= gettext('Ready for your church') ?></h4>
        <?php if ($currentUser->isAdmin()): ?>
        <p class="text-secondary small mb-2"><?= gettext('You have been exploring sample data. When you are ready to use ChurchCRM for your church, reset the database to clear it, then add your people or restore a backup.') ?></p>
        <div class="btn-list">
          <a class="btn btn-sm btn-outline-danger" id="firstWalkReset" href="<?= InputUtils::escapeAttribute($firstWalkUrl('/admin/system/reset')) ?>"><?= gettext('Reset Database') ?></a>
          <a class="btn btn-sm btn-ghost-primary" target="_blank" rel="noopener" href="<?= InputUtils::escapeAttribute(SystemURLs::attributed('https://docs.churchcrm.io/user-guide/data-import', 'first_walk')) ?>"><?= gettext('Bring your data over') ?></a>
        </div>
        <?php else: ?>
        <p class="text-secondary small mb-2"><?= gettext('You have been exploring sample data. Your administrator can clear it when your church is ready to start.') ?></p>
        <a class="btn btn-sm btn-ghost-primary" target="_blank" rel="noopener" href="<?= InputUtils::escapeAttribute(SystemURLs::attributed('https://docs.churchcrm.io/user-guide', 'first_walk')) ?>"><?= gettext('Read the user guide') ?></a>
        <?php endif; ?>
      </div>
      <?php endif; ?>
    </div>
    <div class="card-footer p-2 d-flex align-items-center gap-1">
      <button type="button" class="btn btn-sm btn-link link-secondary px-1" data-first-walk-end="skipped"><?= gettext('Skip tour') ?></button>
      <button type="button" class="btn btn-sm btn-outline-secondary ms-auto<?= $firstWalk['current'] === 0 ? ' d-none' : '' ?>" data-first-walk-back><?= gettext('Back') ?></button>
      <button type="button" class="btn btn-sm btn-primary<?= $firstWalk['current'] === $firstWalkTotal - 1 ? ' d-none' : '' ?>" data-first-walk-next><?= gettext('Next') ?></button>
      <button type="button" class="btn btn-sm btn-primary<?= $firstWalk['current'] === $firstWalkTotal - 1 ? '' : ' d-none' ?>" data-first-walk-end="finished"><?= gettext('Finish') ?></button>
    </div>
  </div>
</div>
