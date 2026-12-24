<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonSignin;
use ChurchCRM\model\ChurchCRM\PortalSigninAuditQuery;
use ChurchCRM\Portal\Auth\PortalPrincipal;
use ChurchCRM\Portal\Auth\PortalSessionMiddleware;
use ChurchCRM\Portal\Auth\PortalSessionStore;
use ChurchCRM\Portal\Auth\SignInAuditEvent;
use ChurchCRM\Portal\Auth\SignInMethod;
use ChurchCRM\Portal\Auth\SignInReason;
use ChurchCRM\Utils\SQLUtils;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__, 2) . '/integration/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'portal_idle_audit_test_' . bin2hex(random_bytes(6));

try {
    $admin->exec("CREATE DATABASE `$schema`");
    $db = new PDO($dsn . ';dbname=' . $schema, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    SQLUtils::sqlImport(APP_ROOT . '/mysql/install/Install.sql', $db);

    $container = Propel::getServiceContainer();
    $container->closeConnections();
    $container->setAdapterClass('default', 'mysql');
    $config = ['dsn' => $dsn . ';dbname=' . $schema, 'user' => $user, 'password' => $password];
    $manager = new ConnectionManagerSingle('default');
    $manager->setConfiguration($config);
    $container->setConnectionManager($manager);
    $container->setDefaultDatasource('default');
    Propel::disableInstancePooling();
    require APP_ROOT . '/ChurchCRM/Config/PropelDatabaseMap.php';
    SystemURLs::init('', ['http://localhost/'], APP_ROOT);
    SystemConfig::init();
    SystemConfig::setValue('bMemberSignIn', '1');
    SystemConfig::setValue('sMemberSignInClassifications', '1');
    SystemConfig::setValue('iPortalIdleMinutes', '1');

    $person = (new Person())
        ->setFirstName('Idle')
        ->setLastName('Tester')
        ->setEmail('idle.tester@example.com')
        ->setClsId(1)
        ->setFmrId(1)
        ->setDateEntered(new DateTimeImmutable('now'));
    $person->save();
    $personId = (int) $person->getId();

    $signin = (new PersonSignin())
        ->setPersonId($personId)
        ->setSessionVersion(1);
    $signin->save();

    $_SESSION = [];
    PortalSessionStore::save(new PortalPrincipal(
        $personId,
        SignInMethod::EMAIL_CODE,
        new DateTimeImmutable('-5 minutes'),
        1,
    ));
    // Backdate PortalLastActivity past the 1-minute idle threshold without sleeping 61s.
    $_SESSION['PortalLastActivity'] = time() - 120;

    $middleware = new PortalSessionMiddleware();
    $method = new ReflectionMethod(PortalSessionMiddleware::class, 'currentSession');
    $method->setAccessible(true);
    [$resolvedPrincipal, $resolvedPerson, $resolvedState] = $method->invoke($middleware, null, true);

    Assert::null($resolvedPrincipal);
    Assert::null($resolvedPerson);
    Assert::null($resolvedState);
    Assert::false(PortalSessionStore::has());

    $audit = PortalSigninAuditQuery::create()
        ->filterByPersonId($personId)
        ->orderById('DESC')
        ->findOne();

    Assert::notNull($audit);
    Assert::same(SignInAuditEvent::SESSION_ENDED->value, $audit->getEvent());
    Assert::same(SignInMethod::EMAIL_CODE->value, $audit->getMethod());
    Assert::same(SignInReason::IDLE->value, $audit->getReason());
} finally {
    $_SESSION = [];
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
