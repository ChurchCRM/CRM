<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\CurrencyFormatter;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\InputUtils;

/**
 * Variables injected by deposits.php route handler:
 *
 * @var string   $sRootPath
 * @var string   $sPageTitle
 * @var string   $sPageSubtitle
 * @var array    $aBreadcrumbs
 * @var array    $deposits       Array of deposit rows from DepositService::searchDeposits()
 * @var \Propel\Runtime\Collection\ObjectCollection $funds  Active DonationFund objects
 * @var array    $tellerList     [personId => 'First Last']
 * @var array    $filters        Active filter values [key => value]
 * @var array<int, array{id: int, label: string}> $availableYears  FY options (newest first)
 * @var int      $selectedFyid    Currently-selected FY ID (0 = All Time)
 * @var int      $currentFyid     Current fiscal-year ID
 * @var array{count: int, total: string} $undeposited  Payments on no deposit, imported history left out
 */

ob_start();
?>
<a href="#" class="btn btn-success" id="newDepositButton" data-bs-toggle="modal" data-bs-target="#newDepositModal">
  <i class="fa-solid fa-circle-plus me-1"></i><?= gettext('New Deposit') ?>
</a>
<?php
$sPageHeaderButtons = ob_get_clean();
$sPageHeaderButtons .= '<a class="btn btn-outline-primary" href="' . InputUtils::escapeAttribute($sRootPath . '/finance/reports/deposits') . '">' . gettext('Deposit Reports') . '</a>';
$sPageHeaderButtons .= '<a class="btn btn-outline-secondary" id="deletedDepositsLink" href="' . InputUtils::escapeAttribute($sRootPath . '/finance/deposit/deleted') . '"><i class="fa-solid fa-trash-can-arrow-up me-1"></i>' . gettext('Deleted Deposits') . '</a>';

require SystemURLs::getDocumentRoot() . '/Include/Header.php';

$dashboardSwitchActive = 'deposits';
include SystemURLs::getDocumentRoot() . '/Include/partials/dashboard-switch.php';

$openDeposits = array_filter($deposits, static fn (array $d): bool => !($d['Closed'] ?? false));
$openTotal = array_sum(array_map(static fn (array $d): float => (float) ($d['totalAmount'] ?? 0), $openDeposits));
$allTotal = array_sum(array_map(static fn (array $d): float => (float) ($d['totalAmount'] ?? 0), $deposits));
$showTeller = array_any($deposits, static fn (array $deposit): bool => trim($deposit['tellerName'] ?? '') !== '');
$selectedFundName = $filters['fundId'];
foreach ($funds as $fund) {
    if ((int) $fund->getId() === (int) $filters['fundId']) {
        $selectedFundName = $fund->getName();
        break;
    }
}

$filterValues = [
    [gettext('From Date'), $filters['dateStart']],
    [gettext('To Date'), $filters['dateEnd']],
    [gettext('Deposit ID'), $filters['depositId']],
    [gettext('Deposit IDs'), $filters['depositIds']],
    [gettext('Amount Min'), $filters['amountMin']],
    [gettext('Amount Max'), $filters['amountMax']],
    [gettext('Fund'), $selectedFundName],
    [gettext('Status'), match ($filters['closed']) {
        '0' => gettext('Open'),
        '1' => gettext('Closed'),
        default => '',
    }],
    [gettext('Teller'), $tellerList[(int) $filters['enteredBy']] ?? $filters['enteredBy']],
];
$activeFilters = [];
foreach ($filterValues as [$label, $value]) {
    if ($value !== '') {
        $activeFilters[] = $label . ': ' . $value;
    }
}
$filterSummary = $activeFilters === [] ? gettext('No additional filters applied.') : implode(' · ', $activeFilters);
?>

<div class="row row-cards mb-3 g-2">
  <?php foreach ([
      ['bg-warning', 'fa-folder-open', (string) count($openDeposits), gettext('Open Deposits')],
      ['bg-warning', 'fa-hand-holding-dollar', CurrencyFormatter::formatHtml($openTotal), gettext('Open total')],
      ['bg-success', 'fa-sack-dollar', CurrencyFormatter::formatHtml($allTotal), gettext('Total deposited')],
      ['bg-primary', 'fa-receipt', (string) count($deposits), gettext('Deposits')],
  ] as [$bg, $icon, $value, $label]) : ?>
  <div class="col-6 col-lg-3">
    <div class="card card-sm">
      <div class="card-body">
        <div class="row align-items-center">
          <div class="col-auto"><span class="<?= $bg ?> text-white avatar rounded-circle"><i class="fa-solid <?= $icon ?> icon"></i></span></div>
          <div class="col">
            <div class="fw-medium text-body"><?= $value ?></div>
            <div class="text-body-secondary"><?= $label ?></div>
          </div>
        </div>
      </div>
    </div>
  </div>
  <?php endforeach; ?>
</div>

  <!-- New Deposit Modal -->
  <div class="modal fade" id="newDepositModal" tabindex="-1" aria-labelledby="newDepositModalLabel" aria-hidden="true">
    <div class="modal-dialog">
      <div class="modal-content">
        <div class="modal-header">
          <h5 class="modal-title" id="newDepositModalLabel"><?= gettext('Add New Deposit') ?></h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= gettext('Close') ?>"></button>
        </div>
        <div class="modal-body">
          <div class="mb-3">
            <label for="depositType" class="form-label"><?= gettext('Deposit Type') ?></label>
            <select class="form-select" id="depositType" name="depositType">
              <option value="Bank" selected><?= gettext('Bank') ?></option>
              <option value="CreditCard"><?= gettext('Credit Card') ?></option>
              <option value="BankDraft"><?= gettext('Bank Draft') ?></option>
            </select>
          </div>
          <div class="mb-3">
            <label for="depositDate" class="form-label"><?= gettext('Deposit Date') ?></label>
            <input type="date" class="form-control" id="depositDate" name="depositDate" value="<?= DateTimeUtils::getTodayDate() ?>">
          </div>
          <div>
            <label for="depositComment" class="form-label"><?= gettext('Deposit Comment') ?></label>
            <textarea class="form-control" id="depositComment" name="depositComment" rows="3" placeholder="<?= InputUtils::escapeAttribute(gettext('Add any additional notes about this deposit')) ?>"></textarea>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= gettext('Cancel') ?></button>
          <button type="button" class="btn btn-primary" id="addNewDeposit"><?= gettext('Add New Deposit') ?></button>
        </div>
      </div>
    </div>
  </div>

  <form id="depositFilterForm" class="card mb-3" method="get" action="<?= InputUtils::escapeAttribute($sRootPath) ?>/finance/deposit/search">
    <div class="card-header flex-wrap gap-2 py-2">
      <div class="d-flex align-items-center flex-wrap gap-2">
        <label for="deposit-slip-fyid" class="form-label mb-0"><?= gettext('Fiscal Year') ?></label>
        <select class="form-select w-auto" id="deposit-slip-fyid" name="fyid" data-auto-submit data-clear="dateStart,dateEnd">
          <option value="0" <?= $selectedFyid === 0 ? 'selected' : '' ?>><?= gettext('All Time') ?></option>
          <?php foreach ($availableYears as $year): ?>
          <option value="<?= (int) $year['id'] ?>" <?= (int) $year['id'] === $selectedFyid ? 'selected' : '' ?>>
            <?= InputUtils::escapeHTML($year['label']) ?>
            <?php if ((int) $year['id'] === $currentFyid): ?> (<?= gettext('Current') ?>)<?php endif; ?>
          </option>
          <?php endforeach; ?>
        </select>
        <button type="button" id="depositFiltersToggle" class="btn btn-outline-secondary collapsed"
                data-bs-toggle="collapse" data-bs-target="#depositSearchForm" aria-expanded="false" aria-controls="depositSearchForm">
          <?= gettext('Filters') ?>
        </button>
      </div>
      <span id="depositFilterSummary" class="text-body-secondary text-truncate" title="<?= InputUtils::escapeAttribute($filterSummary) ?>">
        <?= InputUtils::escapeHTML($filterSummary) ?>
      </span>
    </div>
    <div id="depositSearchForm" class="collapse">
      <div class="card-body">
        <input type="hidden" name="depositIds" value="<?= InputUtils::escapeAttribute($filters['depositIds']) ?>">
        <div class="row g-3">
          <div class="col-md-3">
            <label for="dateStart" class="form-label"><?= gettext('From Date') ?></label>
            <input type="date" class="form-control" id="dateStart" name="dateStart"
                   value="<?= InputUtils::escapeAttribute($filters['dateStart']) ?>">
          </div>
          <div class="col-md-3">
            <label for="dateEnd" class="form-label"><?= gettext('To Date') ?></label>
            <input type="date" class="form-control" id="dateEnd" name="dateEnd"
                   value="<?= InputUtils::escapeAttribute($filters['dateEnd']) ?>">
          </div>
          <div class="col-md-2">
            <label for="depositId" class="form-label"><?= gettext('Deposit ID') ?></label>
            <input type="number" class="form-control" id="depositId" name="depositId"
                   min="1" value="<?= InputUtils::escapeAttribute($filters['depositId']) ?>">
          </div>
          <div class="col-md-2">
            <label for="amountMin" class="form-label"><?= gettext('Amount Min') ?></label>
            <input type="number" class="form-control" id="amountMin" name="amountMin"
                   min="0" step="0.01" value="<?= InputUtils::escapeAttribute($filters['amountMin']) ?>">
          </div>
          <div class="col-md-2">
            <label for="amountMax" class="form-label"><?= gettext('Amount Max') ?></label>
            <input type="number" class="form-control" id="amountMax" name="amountMax"
                   min="0" step="0.01" value="<?= InputUtils::escapeAttribute($filters['amountMax']) ?>">
          </div>
        </div>
        <div class="row g-3 mt-1">
          <div class="col-md-3">
            <label for="fundId" class="form-label"><?= gettext('Fund') ?></label>
            <select class="form-select" id="fundId" name="fundId">
              <option value=""><?= gettext('All Funds') ?></option>
              <?php foreach ($funds as $fund) : ?>
                <option value="<?= (int) $fund->getId() ?>"
                  <?= ((int) $filters['fundId'] === (int) $fund->getId()) ? 'selected' : '' ?>>
                  <?= InputUtils::escapeHTML($fund->getName()) ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-2">
            <label for="closed" class="form-label"><?= gettext('Status') ?></label>
            <select class="form-select" id="closed" name="closed">
              <option value="" <?= $filters['closed'] === '' ? 'selected' : '' ?>><?= gettext('All') ?></option>
              <option value="0" <?= $filters['closed'] === '0' ? 'selected' : '' ?>><?= gettext('Open') ?></option>
              <option value="1" <?= $filters['closed'] === '1' ? 'selected' : '' ?>><?= gettext('Closed') ?></option>
            </select>
          </div>
          <div class="col-md-3">
            <label for="enteredBy" class="form-label"><?= gettext('Teller') ?></label>
            <select class="form-select" id="enteredBy" name="enteredBy">
              <option value=""><?= gettext('All Tellers') ?></option>
              <?php foreach ($tellerList as $tellerId => $tellerName) : ?>
                <option value="<?= (int) $tellerId ?>"
                  <?= ((int) $filters['enteredBy'] === (int) $tellerId) ? 'selected' : '' ?>>
                  <?= InputUtils::escapeHTML($tellerName) ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-md-4 d-flex align-items-end gap-2">
            <button type="submit" class="btn btn-primary">
              <i class="fa-solid fa-search me-1"></i><?= gettext('Search') ?>
            </button>
            <a href="<?= InputUtils::escapeAttribute($sRootPath) ?>/finance/deposit/search" class="btn btn-secondary">
              <i class="fa-solid fa-xmark me-1"></i><?= gettext('Clear') ?>
            </a>
          </div>
        </div>
      </div>
    </div>
  </form>

  <?php if ($undeposited['count'] > 0) : ?>
  <p class="mb-3" id="undepositedPaymentsNotice">
    <i class="fa-solid fa-circle-question text-warning me-1"></i><?= InputUtils::escapeHTML(sprintf(
        ngettext('%1$d payment (%2$s) is not on any deposit.', '%1$d payments (%2$s) are not on any deposit.', $undeposited['count']),
        $undeposited['count'],
        $undeposited['total']
    )) ?>
    <a href="<?= InputUtils::escapeAttribute($sRootPath . '/finance/payment/undeposited') ?>" class="ms-1"><?= gettext('Review') ?></a>
  </p>
  <?php endif; ?>

  <!-- Results Table -->
  <div class="card">
    <div class="card-header d-flex align-items-center flex-wrap gap-2">
      <h3 class="card-title"><?= gettext('Deposits') ?></h3>
      <div class="card-options d-flex align-items-center flex-wrap gap-2">
        <span id="selectedCount" class="badge bg-blue me-2" style="display:none!important"></span>
        <button type="button" id="btnDeleteSelected" class="btn btn-sm btn-danger" disabled>
          <i class="fa-solid fa-trash me-1"></i><?= gettext('Delete') ?>
        </button>
        <button type="button" id="btnExportCSV" class="btn btn-sm btn-success" disabled data-export-type="csv">
          <i class="fa-solid fa-download me-1"></i>CSV
        </button>
        <button type="button" id="btnExportOFX" class="btn btn-sm btn-success" disabled data-export-type="ofx">
          <i class="fa-solid fa-download me-1"></i>OFX
        </button>
        <button type="button" id="btnExportPDF" class="btn btn-sm btn-success" disabled data-export-type="pdf">
          <i class="fa-solid fa-file-pdf me-1"></i>PDF
        </button>
      </div>
    </div>
    <div class="card-body p-0">
      <div class="table-responsive">
        <table id="depositsTable" class="table table-hover table-vcenter card-table data-table">
          <thead>
            <tr>
              <th class="w-1">
                <input type="checkbox" id="selectAllCheckbox" class="form-check-input" aria-label="<?= gettext('Select All') ?>">
              </th>
              <th><?= gettext('ID') ?></th>
              <th><?= gettext('Date') ?></th>
              <th><?= gettext('Type') ?></th>
              <th><?= gettext('Comment') ?></th>
              <th>
                <?php if (!empty($filters['fundId'])) : ?>
                  <?= gettext('Fund Total') ?> <span class="badge bg-orange ms-1" title="<?= InputUtils::escapeAttribute(gettext('Showing total for selected fund only')) ?>"><?= gettext('Fund') ?></span>
                <?php else : ?>
                  <?= gettext('Total') ?>
                <?php endif; ?>
              </th>
              <th><?= gettext('Status') ?></th>
              <?php if ($showTeller) : ?>
                <th><?= gettext('Teller') ?></th>
              <?php endif; ?>
              <th class="w-1"><?= gettext('Actions') ?></th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($deposits as $deposit) : ?>
              <?php
                $depositId    = (int) ($deposit['Id'] ?? 0);
                $depositDate  = InputUtils::escapeHTML($deposit['Date'] ?? '');
                $depositType  = InputUtils::escapeHTML($deposit['Type'] ?? '');
                $depositComm  = InputUtils::escapeHTML($deposit['Comment'] ?? '');
                $totalAmount  = CurrencyFormatter::formatHtml($deposit['totalAmount'] ?? 0);
                $isClosed     = (bool) ($deposit['Closed'] ?? false);
                $tellerName   = InputUtils::escapeHTML($deposit['tellerName'] ?? '');
                $editUrl      = InputUtils::escapeAttribute($sRootPath . '/finance/deposit/' . $depositId);
                $addPayUrl    = InputUtils::escapeAttribute(
                    $sRootPath . '/finance/payment/new?depositId=' . $depositId
                    . '&linkBack=' . urlencode('/finance/deposit/search')
                );
              ?>
              <tr data-deposit-id="<?= $depositId ?>">
                <td>
                  <input type="checkbox" class="form-check-input row-select"
                         data-deposit-id="<?= $depositId ?>">
                </td>
                <td><a href="<?= $editUrl ?>"><?= $depositId ?></a></td>
                <td><?= $depositDate ?></td>
                <td><?= $depositType ?></td>
                <td><?= $depositComm ?></td>
                <td data-order="<?= htmlspecialchars((string) ($deposit['totalAmount'] ?? 0), ENT_QUOTES, 'UTF-8') ?>"><?= $totalAmount ?></td>
                <td>
                  <?php if ($isClosed) : ?>
                    <span class="badge bg-secondary"><?= gettext('Closed') ?></span>
                  <?php else : ?>
                    <span class="badge bg-success"><?= gettext('Open') ?></span>
                  <?php endif; ?>
                </td>
                <?php if ($showTeller) : ?>
                  <td><?= $tellerName ?></td>
                <?php endif; ?>
                <td>
                  <div class="dropdown">
                    <button class="btn btn-sm btn-ghost-secondary" type="button"
                            data-bs-toggle="dropdown" aria-expanded="false">
                      <i class="fa-solid fa-ellipsis-vertical"></i>
                    </button>
                    <div class="dropdown-menu dropdown-menu-end">
                      <a class="dropdown-item" href="<?= $editUrl ?>">
                        <i class="fa-solid fa-eye me-2"></i><?= gettext('View') ?>
                      </a>
                      <a class="dropdown-item" href="<?= $addPayUrl ?>">
                        <i class="fa-solid fa-plus me-2"></i><?= gettext('Add Payment') ?>
                      </a>
                    </div>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>


<script src="<?= SystemURLs::assetVersioned('/skin/v2/finance-deposit-search.min.js') ?>" nonce="<?= SystemURLs::getCSPNonce() ?>"></script>
<?php
require SystemURLs::getDocumentRoot() . '/Include/Footer.php';
