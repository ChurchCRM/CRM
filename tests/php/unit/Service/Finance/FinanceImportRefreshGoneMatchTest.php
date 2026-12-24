<?php

declare(strict_types=1);

use ChurchCRM\Authentication\AuthenticationProviders\LocalAuthentication;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\model\ChurchCRM\Map\PledgeTableMap;
use ChurchCRM\Service\FinanceImportService;
use ChurchCRM\Utils\CSRFUtils;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tester\Assert;

require dirname(__DIR__, 3) . '/bootstrap.php';

SystemURLs::init('', ['http://localhost'], APP_ROOT);
(new ReflectionProperty(SystemConfig::class, 'configs'))->setValue(null, ['iFYMonth' => new class {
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
$db->exec('CREATE TABLE pledge_plg (plg_plgID INTEGER PRIMARY KEY, plg_PledgeOrPayment TEXT, plg_FamID INTEGER, plg_date TEXT, plg_amount DECIMAL, plg_fundID INTEGER, plg_CheckNo INTEGER)');

$user = new class extends User {
    public function isFinanceEnabled(): bool { return true; }
    public function isAdmin(): bool { return true; }
};
$user->setPersonId(7);
$token = CSRFUtils::generateToken();
register_shutdown_function(static function (): void { session_abort(); });
$_SESSION['AuthenticationProvider'] = new class($user) extends LocalAuthentication {
    public function __construct(private User $user) {}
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
    2 => ['type' => 'Payment', 'fund' => 'General', 'date' => '2022-12-01', 'cents' => 4000, 'check' => 0],
    3 => ['type' => 'Payment', 'fund' => 'General', 'date' => '2022-12-03', 'cents' => 6000, 'check' => 123],
    4 => ['type' => 'Payment', 'fund' => 'General', 'date' => '2022-12-04', 'cents' => 7000, 'check' => 0],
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
        $db->exec("INSERT INTO pledge_plg VALUES (2, 'Payment', 2, '2022-12-02', 50, 1, 123)");
        $_SESSION['financeImportDraft'][7] = $legacyDraft($included);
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
        $db->exec('PRAGMA query_only = ON');
        $post($skipped['revision'], 'commit');
        Assert::same(1, (int) $db->query('SELECT COUNT(*) FROM pledge_plg')->fetchColumn(), $label);
        $db->exec('PRAGMA query_only = OFF');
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
$db->exec("INSERT INTO pledge_plg VALUES (1, 'Payment', 2, '2022-12-01', 40, 1, 0), (2, 'Payment', 2, '2022-12-02', 50, 1, 123)");
$_SESSION['financeImportDraft'][7] = $legacyDraft(true);
$post('legacy', 'preview');
$draft = $_SESSION['financeImportDraft'][7];
Assert::same([2, 3], $draft['preview']['duplicates']);
Assert::false($draft['reviewed'][2]['gone'] ?? false);
Assert::same([4], $draft['preview']['included']);
Assert::same($draft['preview']['matches'], $draft['reviewed']);
