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
$db->exec("INSERT INTO pledge_plg VALUES (1, 'Payment', 2, '2022-12-01', 40, 1, 0), (2, 'Payment', 2, '2022-12-02', 50, 1, 123)");
// A legacy commit must only read the existing gifts. Any attempted write fails.
$db->exec('PRAGMA query_only = ON');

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
$records = [
    2 => ['type' => 'Payment', 'fund' => 'General', 'date' => '2022-12-01', 'cents' => 4000, 'check' => 0],
    3 => ['type' => 'Payment', 'fund' => 'General', 'date' => '2022-12-03', 'cents' => 6000, 'check' => 123],
];
$app = AppFactory::create();
require APP_ROOT . '/admin/routes/finance-import.php';
$post = static function (string $revision, string $action, array $include = []) use ($app, $token) {
    $request = (new ServerRequestFactory())->createServerRequest('POST', '/import/finance')
        ->withParsedBody(['revision' => $revision, 'action' => $action, 'csrf_token' => $token, 'include' => $include]);
    return $app->handle($request);
};

foreach (['commit', 'preview'] as $action) {
    $_SESSION['financeImportDraft'][7] = [
        'step' => 6, 'revision' => 'legacy', 'id' => str_repeat('a', 32),
        'records' => $records, 'resolved' => [2 => 2, 3 => 2],
        'funds' => ['General' => ['id' => 1, 'name' => 'General Fund']],
        'overrides' => [2 => '1'],
        'preview' => ['duplicates' => [2], 'included' => [2, 3]],
    ];
    $response = $post('legacy', $action, [2 => '1', 3 => '1']);
    Assert::same(303, $response->getStatusCode());
    Assert::same('/admin/import/finance', $response->getHeaderLine('Location'));
    Assert::contains('Review the updated preview before importing', $_SESSION['financeImportError'][7]);
    $draft = $_SESSION['financeImportDraft'][7];
    Assert::same(6, $draft['step']);
    Assert::same(FinanceImportService::DUPLICATE_REVIEW_VERSION, $draft['duplicateReviewVersion']);
    Assert::notSame('legacy', $draft['revision']);
    Assert::same([], $draft['overrides']);
    Assert::same([2 => 'duplicate', 3 => 'duplicateCheck'], $draft['preview']['skipped']);
    Assert::same([], $draft['preview']['included']);
    Assert::same($draft['preview']['matches'], $draft['reviewed']);

    // Replaying the pre-upgrade form cannot confirm the new preview.
    $response = $post('legacy', 'commit');
    Assert::same('/admin/import/finance', $response->getHeaderLine('Location'));
    Assert::same($draft, $_SESSION['financeImportDraft'][7]);

    // A new review can explicitly include the exact gift under the new policy.
    $response = $post($draft['revision'], 'preview', [2 => '1']);
    Assert::same('/admin/import/finance', $response->getHeaderLine('Location'));
    $reviewed = $_SESSION['financeImportDraft'][7];
    Assert::same([2 => $draft['preview']['matches'][2]], $reviewed['overrides']);
    Assert::same([2], $reviewed['preview']['included']);
    Assert::same([3 => 'duplicateCheck'], $reviewed['preview']['skipped']);
}
Assert::same(2, (int) $db->query('SELECT COUNT(*) FROM pledge_plg')->fetchColumn());
