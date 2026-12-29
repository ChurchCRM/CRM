<?php

declare(strict_types=1);

use ChurchCRM\Authentication\AuthenticationProviders\LocalAuthentication;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\model\ChurchCRM\Map\PledgeTableMap;
use ChurchCRM\Service\FinanceImportCsv;
use ChurchCRM\Service\FinanceImportService;
use ChurchCRM\Utils\CSRFUtils;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tester\Assert;

require dirname(__DIR__, 3) . '/bootstrap.php';

SystemURLs::init('', ['http://localhost'], APP_ROOT);
(new ReflectionProperty(SystemConfig::class, 'configs'))->setValue(null, ['sTimeZone' => new class { public function getValue(): string { return 'UTC'; } }, 'iFYMonth' => new class {
    public function getValue(): string { return '1'; }
}]);

$container = Propel::getServiceContainer();
$container->setAdapterClass('default', 'sqlite');
$manager = new ConnectionManagerSingle('default');
$manager->setConfiguration(['dsn' => 'sqlite::memory:', 'user' => '', 'password' => '']);
$container->setConnectionManager($manager);
$container->setDefaultDatasource('default');
$container->initDatabaseMaps(['default' => [PledgeTableMap::class]]);
$db = Propel::getConnection('default');
$db->exec('CREATE TABLE finance_import_receipt_fir (fir_id TEXT PRIMARY KEY, fir_user_id INTEGER NOT NULL, fir_created_at TEXT NOT NULL, fir_summary TEXT NOT NULL)');
$db->exec('CREATE TABLE donationfund_fun (fun_ID INTEGER PRIMARY KEY, fun_Active TEXT, fun_Name TEXT, fun_Description TEXT, fun_Order INTEGER NOT NULL DEFAULT 0, fun_Category TEXT, import_batch_id INTEGER DEFAULT NULL)');
$db->exec("INSERT INTO donationfund_fun (fun_ID, fun_Active, fun_Name) VALUES (1, 'true', 'General Fund')");
$db->exec('CREATE TABLE import_batch (id INTEGER PRIMARY KEY AUTOINCREMENT, source_file TEXT NOT NULL, record_counts TEXT, report TEXT, created_at TEXT NOT NULL)');
$db->exec('CREATE TABLE person_per (per_ID INTEGER PRIMARY KEY, per_fam_ID INTEGER, import_batch_id INTEGER DEFAULT NULL)');
$db->exec('INSERT INTO person_per (per_ID, per_fam_ID) VALUES (7, 2)');
$db->exec('CREATE TABLE finance_audit_faud (faud_ID INTEGER PRIMARY KEY AUTOINCREMENT, faud_Date TEXT NOT NULL, faud_ActorPerId INTEGER NOT NULL, faud_Action TEXT NOT NULL, faud_EntityType TEXT NOT NULL, faud_EntityId TEXT NOT NULL, faud_Before TEXT, faud_After TEXT)');
$db->exec('CREATE TABLE family_fam (fam_ID INTEGER PRIMARY KEY, fam_Name TEXT, fam_Envelope INTEGER DEFAULT NULL, fam_ExternalID TEXT DEFAULT NULL, fam_DateDeactivated TEXT DEFAULT NULL, import_batch_id INTEGER DEFAULT NULL)');
$db->exec('CREATE TABLE group_grp (grp_ID INTEGER PRIMARY KEY, grp_Type INTEGER DEFAULT NULL, grp_RoleListID INTEGER, grp_DefaultRole INTEGER, grp_Name TEXT, grp_Description TEXT, grp_hasSpecialProps INTEGER, grp_active INTEGER, grp_include_email_export INTEGER, grp_ministry_id INTEGER, import_batch_id INTEGER DEFAULT NULL)');
$db->exec('CREATE TABLE list_lst (lst_ID INTEGER, lst_OptionID INTEGER, lst_OptionName TEXT, import_batch_id INTEGER DEFAULT NULL)');
$db->exec('CREATE TABLE person2group2role_p2g2r (p2g2r_per_ID INTEGER, p2g2r_grp_ID INTEGER, import_batch_id INTEGER DEFAULT NULL)');
$db->exec('CREATE TABLE record2property_r2p (r2p_record_ID INTEGER, r2p_pro_ID INTEGER, import_batch_id INTEGER DEFAULT NULL)');
$db->exec('CREATE TABLE event_attend (event_attend_id INTEGER PRIMARY KEY, import_batch_id INTEGER DEFAULT NULL)');
$db->exec("INSERT INTO family_fam (fam_ID, fam_Name) VALUES (2, 'Test Family')");
$db->exec('CREATE TABLE pledge_plg (plg_plgID INTEGER PRIMARY KEY, plg_PledgeOrPayment TEXT, plg_FamID INTEGER, plg_date TEXT, plg_amount DECIMAL, plg_fundID INTEGER, plg_CheckNo INTEGER, plg_PerID INTEGER DEFAULT NULL, plg_FYID INTEGER DEFAULT NULL, plg_installment_amount DECIMAL DEFAULT NULL, plg_first_installment TEXT DEFAULT NULL, plg_last_installment TEXT DEFAULT NULL, plg_schedule TEXT DEFAULT NULL, plg_method TEXT DEFAULT NULL, plg_comment TEXT DEFAULT NULL, plg_DateLastEdited TEXT DEFAULT NULL, plg_EditedBy INTEGER DEFAULT NULL, plg_depID INTEGER DEFAULT NULL, plg_TransferReference TEXT DEFAULT NULL, plg_Problem INTEGER DEFAULT NULL, plg_scanString TEXT DEFAULT NULL, plg_aut_ID INTEGER DEFAULT NULL, plg_aut_Cleared INTEGER DEFAULT NULL, plg_aut_ResultID INTEGER DEFAULT NULL, plg_NonDeductible DECIMAL DEFAULT NULL, plg_GroupKey TEXT DEFAULT NULL, import_batch_id INTEGER DEFAULT NULL)');

$user = new class extends User {
    public function isFinanceEnabled(): bool { return true; }
    public function isAdmin(): bool { return true; }
    public function isManageFinanceSettingsEnabled(): bool { return true; }
};
$user->setPersonId(7);
$token = CSRFUtils::generateToken();
register_shutdown_function(static function (): void { session_abort(); });
$_SESSION['AuthenticationProvider'] = new class($user) extends LocalAuthentication {
    public function __construct(private readonly User $user) {}
    public function getCurrentUser(): ?User { return $this->user; }
};

$app = AppFactory::create();
require APP_ROOT . '/admin/routes/finance-import.php';
$post = static function (string $revision, string $action, array $include = []) use ($app, $token) {
    $request = (new ServerRequestFactory())->createServerRequest('POST', '/import/finance')
        ->withParsedBody(['revision' => $revision, 'action' => $action, 'csrf_token' => $token, 'include' => $include]);
    return $app->handle($request);
};
$get = static function () use ($app) {
    return $app->handle((new ServerRequestFactory())->createServerRequest('GET', '/import/finance'));
};

$exact = ['reason' => 'duplicate', 'record' => 0, 'payments' => [1], 'check' => null];
$check = ['reason' => 'duplicateCheck', 'record' => 0, 'payments' => [2], 'check' => null];
$records = [
    2 => ['type' => 'Payment', 'fund' => 'General', 'date' => '2022-12-01', 'cents' => 4000, 'check' => 0, 'method' => null, 'deductible' => true, 'schedule' => null, 'end' => null, 'note' => ''],
    3 => ['type' => 'Payment', 'fund' => 'General', 'date' => '2022-12-03', 'cents' => 6000, 'check' => 123, 'method' => null, 'deductible' => true, 'schedule' => null, 'end' => null, 'note' => ''],
    4 => ['type' => 'Payment', 'fund' => 'General', 'date' => '2022-12-04', 'cents' => 7000, 'check' => 0, 'method' => null, 'deductible' => true, 'schedule' => null, 'end' => null, 'note' => ''],
];

// Row 2 was reviewed against posting 1 (excluded or included); row 3 still matches check 123 on posting 2.
$legacyDraft = static fn (bool $included): array => [
    'step' => 6, 'revision' => 'legacy', 'id' => str_repeat('a', 32),
    'records' => $records, 'resolved' => [2 => 2, 3 => 2, 4 => 2],
    'funds' => ['General' => ['id' => 1, 'name' => 'General Fund']],
    'overrides' => $included ? [2 => $exact] : [],
    'reviewed' => [2 => $exact, 3 => $check],
    'preview' => ['duplicates' => [2, 3], 'matches' => [2 => $exact, 3 => $check], 'included' => $included ? [2, 4] : [4]],
];

foreach (['exclusion' => false, 'include' => true] as $case => $included) {
    foreach (['get', 'commit', 'preview'] as $entry) {
        $db->exec('DELETE FROM pledge_plg');
        // Each commit needs its own draft id; a repeated id returns the earlier receipt without importing.
        $db->exec('DELETE FROM finance_import_receipt_fir');
        $db->exec("INSERT INTO pledge_plg (plg_plgID, plg_PledgeOrPayment, plg_FamID, plg_date, plg_amount, plg_fundID, plg_CheckNo) VALUES (2, 'Payment', 2, '2022-12-02', 50, 1, 123)");
        $_SESSION['financeImportDraft'][7] = ['id' => md5($case . $entry)] + $legacyDraft($included);
        unset($_SESSION['financeImportError'][7]);

        if ($entry === 'get') {
            // Rendering needs the family table; the refresh itself runs before rendering.
            try {
                $get();
            } catch (Throwable) {
            }
        } else {
            $response = $post('legacy', $entry, [2 => '1']);
            Assert::same(303, $response->getStatusCode());
            Assert::contains('Review the updated preview before importing', $_SESSION['financeImportError'][7]);
        }
        $draft = $_SESSION['financeImportDraft'][7];
        $label = "$case/$entry";
        Assert::same(FinanceImportService::DUPLICATE_REVIEW_VERSION, $draft['duplicateReviewVersion'], $label);
        Assert::notSame('legacy', $draft['revision'], $label);
        Assert::same([], $draft['overrides'], $label);
        // The row whose match disappeared stays in the review set, skipped, and out of the totals.
        Assert::same([2, 3], $draft['preview']['duplicates'], $label);
        Assert::true($draft['reviewed'][2]['gone'] ?? false, $label);
        Assert::same($draft['reviewed'][2], $draft['preview']['matches'][2], $label);
        Assert::same([4], $draft['preview']['included'], $label);
        Assert::same(1, $draft['preview']['imported'], $label);
        Assert::same('duplicate', $draft['preview']['skipped'][2], $label);
        Assert::same('duplicateCheck', $draft['preview']['skipped'][3], $label);

        // Replaying the old form writes nothing and keeps the refreshed review.
        $post('legacy', 'commit', [2 => '1']);
        Assert::same($draft, $_SESSION['financeImportDraft'][7], $label);

        // Update Preview without choosing the row keeps it skipped and listed.
        $post($draft['revision'], 'preview');
        $unchanged = $_SESSION['financeImportDraft'][7];
        Assert::same([2, 3], $unchanged['preview']['duplicates'], $label);
        Assert::same([4], $unchanged['preview']['included'], $label);
        Assert::same([], $unchanged['overrides'], $label);

        // A new row-level Include choice writes the row into the preview.
        $post($unchanged['revision'], 'preview', [2 => '1']);
        $chosen = $_SESSION['financeImportDraft'][7];
        Assert::same([2 => $draft['reviewed'][2]], $chosen['overrides'], $label);
        Assert::same([2, 4], $chosen['preview']['included'], $label);
        Assert::same([2, 3], $chosen['preview']['duplicates'], $label);

        // Unchecking it again returns it to skipped while it stays listed.
        $post($chosen['revision'], 'preview');
        $skipped = $_SESSION['financeImportDraft'][7];
        Assert::same([], $skipped['overrides'], $label);
        Assert::same([4], $skipped['preview']['included'], $label);
        Assert::same([2, 3], $skipped['preview']['duplicates'], $label);

        // Committing the refreshed preview without a new choice for row 2 never writes row 2.
        $response = $post($skipped['revision'], 'commit');
        Assert::same(303, $response->getStatusCode(), $label);
        Assert::same('/admin/import/finance/summary/' . $skipped['id'], $response->getHeaderLine('Location'), $label);
        Assert::false(isset($_SESSION['financeImportDraft'][7]), $label);
        $receipt = json_decode($db->query('SELECT fir_summary FROM finance_import_receipt_fir WHERE fir_id = ' . $db->quote($skipped['id']))->fetchColumn(), true);
        Assert::same(1, $receipt['imported'], $label);
        Assert::false(isset($receipt['refusal']), $label);
        // Row 4 is imported; row 2 (2022-12-01) stays out, and only the earlier posting for row 3 remains.
        Assert::same(['2022-12-02', '2022-12-04'], $db->query('SELECT plg_date FROM pledge_plg ORDER BY plg_date')->fetchAll(PDO::FETCH_COLUMN), $label);
        Assert::same(0, (int) $db->query("SELECT COUNT(*) FROM pledge_plg WHERE plg_date = '2022-12-01'")->fetchColumn(), $label);
    }
}

// A draft from before match-specific review kept its duplicates only in the stored preview.
$db->exec('DELETE FROM pledge_plg');
$_SESSION['financeImportDraft'][7] = [
    'step' => 6, 'revision' => 'legacy', 'id' => str_repeat('b', 32),
    'records' => $records, 'resolved' => [2 => 2, 3 => 2, 4 => 2],
    'funds' => ['General' => ['id' => 1, 'name' => 'General Fund']],
    'overrides' => [2 => '1'],
    'preview' => ['duplicates' => [2, 3], 'included' => [2, 4]],
];
$post('legacy', 'commit');
$draft = $_SESSION['financeImportDraft'][7];
Assert::same([2, 3], $draft['preview']['duplicates']);
Assert::true($draft['reviewed'][2]['gone'] ?? false);
Assert::same([4], $draft['preview']['included']);

// Without a deletion, the refresh behaves as before: every current match is listed and skipped.
$db->exec("INSERT INTO pledge_plg (plg_plgID, plg_PledgeOrPayment, plg_FamID, plg_date, plg_amount, plg_fundID, plg_CheckNo) VALUES (1, 'Payment', 2, '2022-12-01', 40, 1, 0), (2, 'Payment', 2, '2022-12-02', 50, 1, 123)");
$_SESSION['financeImportDraft'][7] = $legacyDraft(true);
$post('legacy', 'preview');
$draft = $_SESSION['financeImportDraft'][7];
Assert::same([2, 3], $draft['preview']['duplicates']);
Assert::false($draft['reviewed'][2]['gone'] ?? false);
Assert::same([4], $draft['preview']['included']);
Assert::same($draft['preview']['matches'], $draft['reviewed']);

// Two identical CSV rows were both reviewed against the same posting, which was then deleted.
// Withholding the earlier row must not leave the later row skipped without a checkbox.
$pair = ['reason' => 'duplicate', 'record' => 0, 'payments' => [1], 'check' => null];
$pairLater = ['reason' => 'duplicate', 'record' => 2, 'payments' => [], 'check' => null];
$pairRecords = [
    2 => ['type' => 'Payment', 'fund' => 'General', 'date' => '2022-12-01', 'cents' => 4000, 'check' => 0, 'method' => null, 'deductible' => true, 'schedule' => null, 'end' => null, 'note' => ''],
    3 => ['type' => 'Payment', 'fund' => 'General', 'date' => '2022-12-01', 'cents' => 4000, 'check' => 0, 'method' => null, 'deductible' => true, 'schedule' => null, 'end' => null, 'note' => ''],
    4 => ['type' => 'Payment', 'fund' => 'General', 'date' => '2022-12-04', 'cents' => 7000, 'check' => 0, 'method' => null, 'deductible' => true, 'schedule' => null, 'end' => null, 'note' => ''],
];
$db->exec('DELETE FROM pledge_plg');
$_SESSION['financeImportDraft'][7] = [
    'step' => 6, 'revision' => 'legacy', 'id' => str_repeat('c', 32),
    'duplicateReviewVersion' => 1,
    'records' => $pairRecords, 'resolved' => [2 => 2, 3 => 2, 4 => 2],
    'funds' => ['General' => ['id' => 1, 'name' => 'General Fund']],
    'overrides' => [],
    'reviewed' => [2 => $pair, 3 => $pairLater],
    'preview' => ['duplicates' => [2, 3], 'matches' => [2 => $pair, 3 => $pairLater], 'included' => [4]],
];
$post('legacy', 'preview');
$draft = $_SESSION['financeImportDraft'][7];
Assert::same(FinanceImportService::DUPLICATE_REVIEW_VERSION, $draft['duplicateReviewVersion']);
Assert::same([2, 3], $draft['preview']['duplicates']);
Assert::true($draft['reviewed'][2]['gone'] ?? false);
Assert::true($draft['reviewed'][3]['gone'] ?? false);
Assert::same([4], $draft['preview']['included']);

// Only the later row can be included.
$post($draft['revision'], 'preview', [3 => '1']);
$later = $_SESSION['financeImportDraft'][7];
Assert::same([3 => $draft['reviewed'][3]], $later['overrides']);
Assert::same([3, 4], $later['preview']['included']);
Assert::same([2, 3], $later['preview']['duplicates']);

// Only the earlier row can be included.
$post($later['revision'], 'preview', [2 => '1']);
$earlier = $_SESSION['financeImportDraft'][7];
Assert::same([2, 4], $earlier['preview']['included']);
Assert::true(in_array(3, $earlier['preview']['duplicates'], true));

// Including only the earlier row gives the later one a temporary CSV match; its gone evidence survives it.
$post($earlier['revision'], 'preview');
$post($_SESSION['financeImportDraft'][7]['revision'], 'preview', [2 => '1']);
$post($_SESSION['financeImportDraft'][7]['revision'], 'preview', [3 => '1']);
$switched = $_SESSION['financeImportDraft'][7];
Assert::same([2, 3], $switched['preview']['duplicates']);
Assert::same([4], $switched['preview']['included']);
$post($switched['revision'], 'preview', [3 => '1']);
Assert::same([3, 4], $_SESSION['financeImportDraft'][7]['preview']['included']);

// Gone evidence follows its gift: a new file or mapping must not move it onto another one.
$gone = ['reason' => 'duplicate', 'record' => 0, 'payments' => [], 'check' => null, 'gone' => true];
$gift = static fn (string $date, int $cents): array => ['type' => 'Payment', 'fund' => 'General', 'family' => 'Test Family', 'date' => $date, 'cents' => $cents, 'check' => null];
$remap = static function (array $rows, string $action = 'next') use ($app, $token, $gift, $gone): array {
    $_SESSION['financeImportDraft'][7] = [
        'step' => 3, 'revision' => 'remap', 'id' => str_repeat('d', 32), 'mode' => 'Payment',
        'csv' => ['headers' => ['Family', 'Date', 'Amount', 'Fund', 'Note'], 'rows' => $rows],
        'records' => [2 => $gift('2022-12-01', 4000), 3 => $gift('2022-12-04', 7000)],
        'reviewed' => [2 => $gone],
        'preview' => ['duplicates' => [2], 'matches' => [2 => $gone], 'included' => [3]],
    ];
    unset($_SESSION['financeImportError'][7]);
    $app->handle((new ServerRequestFactory())->createServerRequest('POST', '/import/finance')->withParsedBody([
        'revision' => 'remap', 'action' => $action, 'csrf_token' => $token, 'dateOrder' => 'iso', 'decimal' => '.',
        'mapping' => ['family' => '0', 'date' => '1', 'amount' => '2', 'fund' => '3', 'note' => '4'],
    ]));
    Assert::same(4, $_SESSION['financeImportDraft'][7]['step'], $_SESSION['financeImportError'][7] ?? '');

    return $_SESSION['financeImportDraft'][7]['reviewed'];
};
$old = ['Test Family', '2022-12-01', '40.00', 'General', ''];
$other = ['Test Family', '2022-12-09', '99.00', 'General', ''];
Assert::same([2 => $gone], $remap([2 => [...array_slice($old, 0, 4), 'edited note']]));
Assert::same([], $remap([2 => $other]));
Assert::same([3 => $gone], $remap([2 => $other, 3 => $old]));
// A skip with nothing left to skip reads the records first; evidence still follows its gift.
Assert::same([3 => $gone], $remap([2 => $other, 3 => $old], 'skip-invalid'));

// Evidence is per gift and is never forgotten: each draft below keeps its state from one post to the next.
$reread = static function (array $rows, string $action = 'next') use ($app, $token): array {
    $_SESSION['financeImportDraft'][7] = ['step' => 3, 'revision' => 'remap', 'csv' => ['headers' => ['Family', 'Date', 'Amount', 'Fund', 'Note'], 'rows' => $rows]] + $_SESSION['financeImportDraft'][7];
    unset($_SESSION['financeImportError'][7]);
    $app->handle((new ServerRequestFactory())->createServerRequest('POST', '/import/finance')->withParsedBody([
        'revision' => 'remap', 'action' => $action, 'csrf_token' => $token, 'dateOrder' => 'iso', 'decimal' => '.',
        'mapping' => ['family' => '0', 'date' => '1', 'amount' => '2', 'fund' => '3', 'note' => '4'],
    ]));

    return $_SESSION['financeImportDraft'][7];
};
$start = static function (array $records, array $reviewed): void {
    $_SESSION['financeImportDraft'][7] = ['step' => 3, 'mode' => 'Payment', 'id' => str_repeat('e', 32), 'records' => $records, 'reviewed' => $reviewed];
};

// A new file without the gift, then one with it again.
$start([2 => $gift('2022-12-01', 4000)], [2 => $gone]);
Assert::same([], $reread([2 => $other])['reviewed']);
Assert::same([3 => $gone], $reread([2 => $other, 3 => $old])['reviewed']);

// A row that stops being readable, is skipped, and is read again later.
$start([2 => $gift('2022-12-01', 4000)], [2 => $gone]);
$skipped = $reread([2 => ['Test Family', 'not a date', '40.00', 'General', '']]);
Assert::same(3, $skipped['step']);
$_SESSION['financeImportDraft'][7] = $skipped;
$broken = [2 => ['Test Family', 'not a date', '40.00', 'General', '']];
$_SESSION['financeImportDraft'][7]['csv']['rows'] = $broken;
$app->handle((new ServerRequestFactory())->createServerRequest('POST', '/import/finance')->withParsedBody([
    'revision' => $skipped['revision'], 'action' => 'skip-invalid', 'csrf_token' => $token, 'dateOrder' => 'iso', 'decimal' => '.',
    'rowErrorToken' => FinanceImportCsv::rowErrorSignature('Payment', $skipped['mapping'], 'iso', '.', $skipped['rowErrors']),
    'mapping' => ['family' => '0', 'date' => '1', 'amount' => '2', 'fund' => '3', 'note' => '4'],
]));
Assert::same(4, $_SESSION['financeImportDraft'][7]['step']);
Assert::same([], $_SESSION['financeImportDraft'][7]['reviewed']);
Assert::same([2 => $gone], $reread([2 => $old])['reviewed']);

// Identical gifts: an unchanged row keeps its own state and never takes the excluded copy's.
$twins = [2 => $gift('2022-12-01', 4000), 3 => $gift('2022-12-01', 4000)];
$start($twins, [3 => $gone]);
Assert::same([], $reread([2 => $old])['reviewed']);
Assert::same([3 => $gone], $reread([2 => $old, 3 => $old])['reviewed']);
Assert::same([4 => $gone], $reread([2 => $old, 4 => $old])['reviewed']);

// Skipping the family and restoring it keeps the evidence for a row whose match disappeared.
$db->exec('DELETE FROM pledge_plg');
$db->exec('DELETE FROM finance_import_receipt_fir');
$_SESSION['financeImportDraft'][7] = ['id' => str_repeat('f', 32), 'resolved' => [2 => null, 3 => 2, 4 => 2], 'duplicateReviewVersion' => 1] + $legacyDraft(false);
$post('legacy', 'preview');
$away = $_SESSION['financeImportDraft'][7];
Assert::same('unmatched', $away['preview']['skipped'][2]);
Assert::true($away['reviewed'][2]['gone'] ?? false);
$_SESSION['financeImportDraft'][7] = ['resolved' => [2 => 2, 3 => 2, 4 => 2], 'duplicateReviewVersion' => 1] + $away;
$post($away['revision'], 'preview');
$back = $_SESSION['financeImportDraft'][7];
Assert::same([2, 3], $back['preview']['duplicates']);
Assert::same([4], $back['preview']['included']);
$post($back['revision'], 'commit');
Assert::same(0, (int) $db->query("SELECT COUNT(*) FROM pledge_plg WHERE plg_date = '2022-12-01'")->fetchColumn());
