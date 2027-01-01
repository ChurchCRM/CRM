<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\GivingStatementService;
use ChurchCRM\Utils\InputUtils;

require SystemURLs::getDocumentRoot() . '/Include/Header.php';
require __DIR__ . '/../_charity-details-banner.php';

$year = $overview['year'];
$root = SystemURLs::getRootPath();
$period = http_build_query([
    'DateStart' => $overview['startDate'],
    'DateEnd' => $overview['endDate'],
    'datetype' => 'Payment',
]);
$statementsUrl = $root . '/finance/reports/giving-statements?' . $period;
$hasStatements = $overview['statements']['gifts'] > 0;
$hasCsv = $hasStatements || $overview['csvAnonymous'] > 0;
$setupProblems = GivingStatementService::statementSetupProblems();
$statementsBlocked = GivingStatementService::statementsBlocked();
$isAdmin = AuthenticationManager::getCurrentUser()->isAdmin();

$confirmCounts = array_map(static fn (array $list): int => $list['count'], $overview['toConfirm']);
$toReview = $confirmCounts[GivingStatementService::CONFIRM_OPEN_DEPOSIT] + $confirmCounts[GivingStatementService::CONFIRM_NO_DEPOSIT];
$anonymousToReview = $overview['toConfirm'][GivingStatementService::CONFIRM_OPEN_DEPOSIT]['anonymous'] + $overview['toConfirm'][GivingStatementService::CONFIRM_NO_DEPOSIT]['anonymous'];
$confirmTexts = array_filter([
    $confirmCounts[GivingStatementService::CONFIRM_PROBLEM] > 0 ? sprintf(gettext('Left off statements as a problem: %d'), $confirmCounts[GivingStatementService::CONFIRM_PROBLEM]) : '',
    $toReview > $anonymousToReview ? sprintf(gettext('On statements, to confirm: %d'), $toReview - $anonymousToReview) : '',
    $anonymousToReview > 0 ? sprintf(gettext('Anonymous, in the CSV, to confirm: %d'), $anonymousToReview) : '',
    $confirmCounts[GivingStatementService::CONFIRM_IMPORTED] > 0 ? sprintf(gettext('Imported, on no deposit: %d'), $confirmCounts[GivingStatementService::CONFIRM_IMPORTED]) : '',
]);

// Each step: state is ok / warn / info; the link takes the team to where it is fixed.
$steps = [
    [
        'id' => 'yearChurchInfo',
        'state' => $setupProblems === [] ? 'ok' : 'warn',
        'title' => gettext('Church Information'),
        'text' => $setupProblems === []
            ? gettext('The church name and address are filled in for the statement letterhead.')
            : sprintf(gettext('Still missing for the statement letterhead: %s.'), implode(', ', $setupProblems)),
        'url' => $isAdmin ? $root . '/admin/system/church-info' : '',
        'label' => gettext('Edit'),
    ],
    [
        'id' => 'yearDeposits',
        'state' => $overview['openDeposits'] === 0 ? 'ok' : 'warn',
        'title' => gettext('Close All Deposits'),
        'text' => $overview['openDeposits'] === 0
            ? gettext('Every deposit dated in this year or holding its gifts is closed.')
            : sprintf(gettext('%d open deposits are dated in this year or hold its gifts. Close them so every gift is final before statements go out.'), $overview['openDeposits']),
        'url' => $root . '/finance/deposit/search?' . http_build_query(['fyid' => 0, 'closed' => 0, 'depositIds' => implode(',', $overview['openDepositIds'])]),
        'label' => gettext('View'),
    ],
    [
        'id' => 'yearConfirm',
        'state' => $toReview + $confirmCounts[GivingStatementService::CONFIRM_PROBLEM] > 0 ? 'warn' : ($confirmTexts !== [] ? 'info' : 'ok'),
        'title' => gettext('Payments to Confirm'),
        'text' => $confirmTexts === []
            ? gettext('No payment in this year is marked as a problem, waiting in an open deposit, or off a deposit.')
            : implode(' · ', $confirmTexts),
        'url' => '',
        'label' => gettext('Review'),
        'confirm' => $confirmTexts !== [],
    ],
    [
        'state' => $overview['unassigned'] === 0 ? 'ok' : 'info',
        'title' => gettext('Anonymous'),
        'text' => $overview['unassigned'] === 0
            ? gettext('Every gift has a giver.')
            : sprintf(gettext('%d gifts have no giver. They cannot be on a statement.'), $overview['unassigned']),
        'url' => $root . '/finance/reports',
        'label' => gettext('Financial Reports'),
    ],
];
$badge = ['ok' => 'bg-green-lt text-green', 'warn' => 'bg-warning text-dark', 'info' => 'bg-blue-lt text-blue'];
$icon = ['ok' => 'fa-check', 'warn' => 'fa-exclamation', 'info' => 'fa-info'];
?>

<div class="container-fluid">
    <?php
    $presetReport = 'year-end';
    $presetForm = 'yearForm';
    require SystemURLs::getDocumentRoot() . '/Include/ReportPresets.php';
    ?>

    <form method="GET" class="card mb-3" id="yearForm">
        <div class="card-body d-flex flex-wrap align-items-end gap-3">
            <div>
                <label for="year" class="form-label fw-bold mb-1"><?= GivingStatementService::usesCalendarYear() ? gettext('Statement Year') : gettext('Church Fiscal Year') ?></label>
                <select name="year" id="year" class="form-select">
                    <?php foreach ($years as $option) : ?>
                        <option value="<?= (int) $option ?>" <?= $option === $year ? 'selected' : '' ?>><?= InputUtils::escapeHTML(GivingStatementService::yearLabel($option)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button type="submit" class="btn btn-primary" id="showYear"><i class="fa-solid fa-calendar-check me-1"></i><?= gettext('Show') ?></button>
            <span class="text-body-secondary small mb-2"><?= InputUtils::escapeHTML($overview['label']) ?> · <?= InputUtils::escapeHTML($overview['startDate']) ?> – <?= InputUtils::escapeHTML($overview['coveredThrough']) ?></span>
            <?php if (substr($overview['startDate'], 5) !== '01-01') : ?>
                <div class="w-100 text-body-secondary small" id="fiscalYearNote">
                    <i class="fa-solid fa-circle-info me-1"></i><?= gettext('Statements follow your church fiscal year, which does not start on January 1. Donors file taxes on the calendar year: set Statement year to Calendar year on Statement Settings.') ?>
                </div>
            <?php endif; ?>
        </div>
    </form>

    <div class="row row-cards mb-3" id="yearSummary">
        <?php foreach ([
            [gettext('Giving Statements'), (string) $overview['statements']['statements'], 'yearStatements'],
            [gettext('Payments'), (string) $overview['statements']['gifts'], 'yearGifts'],
            [gettext('Total'), $overview['statements']['total'], 'yearTotal'],
            [gettext('Have an email'), (string) $overview['emailable'], 'yearEmailable'],
            [gettext('Mail only'), (string) $overview['mailOnly'], 'yearMailOnly'],
        ] as [$label, $value, $id]) : ?>
            <div class="col-6 col-lg">
                <div class="card card-sm"><div class="card-body">
                    <div class="text-secondary"><?= InputUtils::escapeHTML($label) ?></div>
                    <div class="h2 mb-0" id="<?= $id ?>"><?= InputUtils::escapeHTML($value) ?></div>
                </div></div>
            </div>
        <?php endforeach; ?>
    </div>
    <?php if ($overview['statements']['giftsInKind']['gifts'] > 0) : ?>
        <p class="text-body-secondary small mt-n2 mb-3" id="yearGiftsInKind">
            <i class="fa-solid fa-box-open me-1"></i><?= InputUtils::escapeHTML(sprintf(ngettext('%1$d gift in kind, valued at %2$s by its giver, is not in the total.', '%1$d gifts in kind, valued at %2$s by their givers, are not in the total.', $overview['statements']['giftsInKind']['gifts']), $overview['statements']['giftsInKind']['gifts'], $overview['statements']['giftsInKind']['estimate'])) ?>
        </p>
    <?php endif; ?>

    <div class="row row-cards">
        <div class="col-lg-7">
            <div class="card mb-3">
                <div class="card-header"><h3 class="card-title"><i class="fa-solid fa-clipboard-check me-2"></i>1. <?= gettext('Check the year') ?></h3></div>
                <div class="list-group list-group-flush" id="yearChecklist">
                    <?php foreach ($steps as $step) : ?>
                        <div class="list-group-item d-flex align-items-center"<?php if (isset($step['id'])) : ?> id="<?= $step['id'] ?>"<?php endif; ?>>
                            <span class="avatar avatar-sm rounded-circle flex-shrink-0 me-3 <?= $badge[$step['state']] ?>"><i class="fa-solid <?= $icon[$step['state']] ?>"></i></span>
                            <div class="flex-grow-1">
                                <strong><?= InputUtils::escapeHTML($step['title']) ?></strong>
                                <p class="mb-0 small text-body-secondary"><?= InputUtils::escapeHTML($step['text']) ?></p>
                            </div>
                            <?php if ($step['url'] !== '') : ?>
                                <a href="<?= InputUtils::escapeAttribute($step['url']) ?>" class="btn btn-sm btn-outline-secondary flex-shrink-0 ms-2"><?= InputUtils::escapeHTML($step['label']) ?></a>
                            <?php elseif ($step['confirm'] ?? false) : ?>
                                <button type="button" class="btn btn-sm btn-outline-secondary flex-shrink-0 ms-2" data-bs-toggle="collapse" data-bs-target="#yearConfirmDetails" aria-expanded="false" aria-controls="yearConfirmDetails" id="yearConfirmToggle"><?= InputUtils::escapeHTML($step['label']) ?></button>
                            <?php endif; ?>
                        </div>
                        <?php if ($step['confirm'] ?? false) : ?>
                            <div class="collapse border-bottom" id="yearConfirmDetails">
                                <?php
                                $toConfirm = $overview['toConfirm'];
                                $confirmPrefix = 'yearConfirm';
                                $confirmOpen = true;
                                require __DIR__ . '/_payments-to-confirm.php';
                                ?>
                            </div>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </div>
            </div>

        </div>

        <div class="col-lg-5">
            <div class="card mb-3">
                <div class="card-header"><h3 class="card-title"><i class="fa-solid fa-pen-to-square me-2"></i>2. <?= gettext('Set up the statement') ?></h3></div>
                <div class="card-body d-grid gap-2">
                    <?php if (GivingStatementService::isCanadianChurch()) : ?>
                        <div class="alert alert-info mb-0" role="status" id="canadian-receipts-info"><?= gettext('Your church country is Canada, so Canadian official receipts are also available when you generate statements.') ?> <a href="<?= $root ?>/finance/receipts" id="receiptRegisterLink"><?= gettext('Receipt Register') ?></a></div>
                    <?php endif; ?>
                    <?php if (AuthenticationManager::getCurrentUser()->isManageFinanceSettingsEnabled()) : ?>
                    <a href="<?= $root ?>/finance/statements/settings" class="btn btn-outline-primary" id="statementSettingsLink"><i class="fa-solid fa-sliders me-1"></i><?= gettext('Statement Settings') ?></a>
                    <?php endif; ?>
                    <a href="<?= $root ?>/finance/reports/giving-statements/sample" class="btn btn-outline-secondary" id="sampleLetter" target="_blank" rel="noopener"><i class="fa-solid fa-file-pdf me-1"></i><?= gettext('Preview Sample Letter') ?></a>
                    <div class="form-text"><?= gettext('Letter wording, charity details and PDF handling are set once on Statement Settings.') ?></div>
                </div>
            </div>
            <div class="card mb-3">
                <div class="card-header"><h3 class="card-title"><i class="fa-solid fa-file-invoice-dollar me-2"></i>3. <?= gettext('Generate Tax Statements') ?> <?= InputUtils::escapeHTML($overview['label']) ?></h3></div>
                <div class="card-body d-grid gap-2">
                    <?php if ($statementsBlocked) : ?>
                        <div class="alert alert-danger mb-0" role="alert" id="yearChurchNameMissing"><?= gettext('Statements cannot be generated until the church name is filled in on Church Information.') ?></div>
                    <?php endif; ?>
                    <?php if ($hasCsv) : ?>
                        <?php if ($hasStatements && !$statementsBlocked) : ?>
                        <a class="btn btn-primary" id="yearPdf" href="<?= InputUtils::escapeAttribute($root . '/finance/reports/giving-statements/download?output=pdf&' . $period) ?>"><i class="fa-solid fa-file-pdf me-1"></i><?= gettext('Download PDF') ?></a>
                        <?php endif; ?>
                        <a class="btn btn-outline-primary" id="yearCsv" href="<?= InputUtils::escapeAttribute($root . '/finance/reports/giving-statements/download?output=csv&' . $period) ?>"><i class="fa-solid fa-file-csv me-1"></i><?= gettext('Download CSV') ?></a>
                    <?php else : ?>
                        <div class="alert alert-warning mb-0" id="yearEmpty"><strong><?= gettext('No Data Found') ?></strong></div>
                    <?php endif; ?>
                    <a class="btn btn-outline-secondary" id="customStatements" href="<?= InputUtils::escapeAttribute($statementsUrl . ($hasCsv ? '&preview=1' : '')) ?>"><i class="fa-solid fa-sliders me-1"></i><?= gettext('Review and Filter') ?></a>
                    <div class="form-text"><?= gettext('Download sends every donor in the year. Review and Filter shows the totals first and lets you narrow by family, fund, class or date.') ?></div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php require SystemURLs::getDocumentRoot() . '/Include/Footer.php'; ?>
