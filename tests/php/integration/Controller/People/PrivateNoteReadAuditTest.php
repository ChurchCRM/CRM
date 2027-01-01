<?php

declare(strict_types=1);

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\Authentication\AuthenticationProviders\LocalAuthentication;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\ConfigQuery;
use ChurchCRM\model\ChurchCRM\Note;
use ChurchCRM\model\ChurchCRM\RoleAuditQuery;
use ChurchCRM\Utils\SQLUtils;
use ChurchCRM\Utils\VersionUtils;
use Laminas\Diactoros\ServerRequestFactory;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Slim\Factory\AppFactory;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'private_note_read_test_' . bin2hex(random_bytes(6));

try {
    $admin->exec("CREATE DATABASE `$schema`");
    $db = new PDO($dsn . ';dbname=' . $schema, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    SQLUtils::sqlImport(APP_ROOT . '/mysql/install/Install.sql', $db);
    $db->prepare('INSERT INTO version_ver (ver_version, ver_update_start, ver_update_end) VALUES (?, NOW(), NOW())')->execute([VersionUtils::getInstalledVersion()]);
    $container = Propel::getServiceContainer();
    $container->setAdapterClass('default', 'mysql');
    $manager = new ConnectionManagerSingle('default');
    $manager->setConfiguration(['dsn' => $dsn . ';dbname=' . $schema, 'user' => $user, 'password' => $password]);
    $container->setConnectionManager($manager);
    $container->setDefaultDatasource('default');
    require APP_ROOT . '/ChurchCRM/Config/PropelDatabaseMap.php';
    SystemURLs::init('', ['http://localhost/'], APP_ROOT);
    SystemConfig::init(ConfigQuery::create()->find());
    SystemConfig::setValue('sAuthorizationMode', 'both');

    $db->exec("INSERT INTO person_per (per_ID, per_FirstName, per_LastName, per_DateEntered) VALUES (2, 'Ann', 'Author', NOW())");
    $db->exec("INSERT INTO user_usr (usr_per_ID, usr_UserName, usr_Notes) VALUES (2, 'ann.author', 1)");
    $db->exec("INSERT INTO person_per (per_ID, per_FirstName, per_LastName, per_DateEntered) VALUES (3, 'Al', 'Admin', NOW())");
    $db->exec("INSERT INTO user_usr (usr_per_ID, usr_UserName, usr_Notes, usr_Admin) VALUES (3, 'al.admin', 1, 1)");
    $makeNote = static function (int $authorId, bool $private, string $text): Note {
        $note = (new Note())->setPerId(1)->setType('note')->setText($text)->setPrivate((int) $private);
        $note->setEntered($authorId);
        $note->save();

        return $note;
    };
    $own = $makeNote(1, true, 'Owner private note');
    $public = $makeNote(2, false, 'Public note');
    $other = $makeNote(2, true, 'Confidential note body');

    $session = (new ReflectionClass(LocalAuthentication::class))->newInstanceWithoutConstructor();
    $session->__unserialize(['currentUserId' => 1, 'authenticated' => true]);
    AuthenticationManager::restoreSessionProvider($session);
    $app = AppFactory::create();
    require APP_ROOT . '/api/routes/people/notes.php';
    $read = static function (Note $note) use ($app): array {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/note/' . $note->getId());
        $response = $app->handle($request);
        Assert::same(200, $response->getStatusCode());

        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR)['note'];
    };

    Assert::same($own->getText(), $read($own)['text']);
    Assert::same($public->getText(), $read($public)['text']);
    Assert::same(0, RoleAuditQuery::create()->count());

    Assert::same($other->getText(), $read($other)['text']);
    $audits = RoleAuditQuery::create()->find();
    Assert::count(1, $audits);
    $audit = $audits[0];
    Assert::same(1, $audit->getActorUserId());
    Assert::same('notes.private.read', $audit->getAction());
    Assert::same(['noteId' => $other->getId()], json_decode($audit->getDetail(), true, flags: JSON_THROW_ON_ERROR));
    Assert::type(DateTimeInterface::class, $audit->getTime());

    // Old-style Admin (usr_Admin = 1), not the Owner: reading own private or public note logs nothing,
    // reading another author's private note logs one notes.private.read row.
    $adminOwn = $makeNote(3, true, 'Admin private note');
    $adminSession = (new ReflectionClass(LocalAuthentication::class))->newInstanceWithoutConstructor();
    $adminSession->__unserialize(['currentUserId' => 3, 'authenticated' => true]);
    AuthenticationManager::restoreSessionProvider($adminSession);

    Assert::same($adminOwn->getText(), $read($adminOwn)['text']);
    Assert::same($public->getText(), $read($public)['text']);
    Assert::same(1, RoleAuditQuery::create()->count());

    Assert::same($other->getText(), $read($other)['text']);
    $adminAudits = RoleAuditQuery::create()->orderById()->find();
    Assert::count(2, $adminAudits);
    $adminAudit = $adminAudits[1];
    Assert::same(3, $adminAudit->getActorUserId());
    Assert::same('notes.private.read', $adminAudit->getAction());
    Assert::same(['noteId' => $other->getId()], json_decode($adminAudit->getDetail(), true, flags: JSON_THROW_ON_ERROR));
    Assert::type(DateTimeInterface::class, $adminAudit->getTime());
} finally {
    Propel::getServiceContainer()->closeConnections();
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
