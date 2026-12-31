<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\VolunteerAssignment;
use ChurchCRM\model\ChurchCRM\VolunteerNotification;
use ChurchCRM\model\ChurchCRM\VolunteerOccurrenceQuery;
use ChurchCRM\Utils\SQLUtils;
use ChurchCRM\Volunteer\Service\VolunteerAssignmentService;
use ChurchCRM\Volunteer\Service\VolunteerNotificationService;
use Propel\Runtime\Connection\ConnectionFactory;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__, 2) . '/integration/bootstrap.php';

/**
 * Records who is asked again instead of queueing mail, and lets the test act on its own
 * connection in the middle of the re-ask (#14865).
 */
final class InterleavedReaskNotifications extends VolunteerNotificationService
{
    /** @var int[] */
    public array $asked = [];

    /** @var (callable(VolunteerAssignment): void)|null */
    public $during = null;

    public function requeueForMovedOccurrence(VolunteerAssignment $assignment): VolunteerNotification
    {
        $this->asked[] = (int) $assignment->getId();
        if ($this->during !== null) {
            $during = $this->during;
            $this->during = null;
            $during($assignment);
        }

        return new VolunteerNotification();
    }
}

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'volunteer_reask_lock_test_' . bin2hex(random_bytes(6));

try {
    $admin->exec("CREATE DATABASE `$schema`");
    $db = new PDO($dsn . ';dbname=' . $schema, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    SQLUtils::sqlImport(APP_ROOT . '/mysql/install/Install.sql', $db);
    $config = ['dsn' => $dsn . ';dbname=' . $schema, 'user' => $user, 'password' => $password];
    $container = Propel::getServiceContainer();
    $container->closeConnections();
    $container->setAdapterClass('default', 'mysql');
    $manager = new ConnectionManagerSingle('default');
    $manager->setConfiguration($config);
    $container->setConnectionManager($manager);
    $container->setDefaultDatasource('default');
    Propel::disableInstancePooling();
    require APP_ROOT . '/ChurchCRM/Config/PropelDatabaseMap.php';
    SystemURLs::init('', ['http://localhost/'], APP_ROOT);
    SystemConfig::init();

    $first = Propel::getWriteConnection('default');
    $second = ConnectionFactory::create($config, $container->getAdapter('default'));
    $first->exec('SET SESSION innodb_lock_wait_timeout = 1');
    $second->exec('SET SESSION innodb_lock_wait_timeout = 1');

    // One occurrence with two positions held by the install's admin (person 1), both said yes.
    $db->exec("INSERT INTO volunteer_ministry_vmin (vmin_ID, vmin_Name, vmin_CreatedDate) VALUES (1, 'Greeters', NOW())");
    $db->exec("INSERT INTO volunteer_team_vtem (vtem_ID, vtem_vmin_ID, vtem_Name) VALUES (1, 1, 'Sunday')");
    $db->exec("INSERT INTO volunteer_position_vpos (vpos_ID, vpos_vmin_ID, vpos_vtem_ID, vpos_Name) VALUES (1, 1, 1, 'Greeter'), (2, 1, 1, 'Usher')");
    $db->exec("INSERT INTO volunteer_schedule_vsch (vsch_ID, vsch_vmin_ID, vsch_vtem_ID, vsch_Name, vsch_LinkMode, vsch_WindowStart)
        VALUES (1, 1, 1, 'Sunday greeters', 'ministry', CURDATE())");
    $db->exec("INSERT INTO volunteer_occurrence_vocc (vocc_ID, vocc_vsch_ID, vocc_OccurrenceDate, vocc_GeneratedDate)
        VALUES (1, 1, CURDATE() + INTERVAL 7 DAY, NOW())");
    $db->exec("INSERT INTO volunteer_assignment_vasg (vasg_ID, vasg_vocc_ID, vasg_vpos_ID, vasg_per_ID, vasg_Status, vasg_AssignedDate)
        VALUES (1, 1, 1, 1, 'accepted', NOW()), (2, 1, 2, 1, 'accepted', NOW())");

    $status = static fn (int $id): string => (string) $db->query("SELECT vasg_Status FROM volunteer_assignment_vasg WHERE vasg_ID = $id")->fetchColumn();
    $reset = static function () use ($db): void {
        $db->exec("UPDATE volunteer_assignment_vasg SET vasg_Status = 'accepted', vasg_RespondedDate = NOW()");
    };
    $cancel = static fn (int $id): int => (int) $second->exec("UPDATE volunteer_assignment_vasg SET vasg_Status = 'cancelled' WHERE vasg_ID = $id");
    $occurrence = VolunteerOccurrenceQuery::create()->findPk(1);
    $fresh = static function (): array {
        $notifications = new InterleavedReaskNotifications();

        return [$notifications, new VolunteerAssignmentService(null, null, null, null, $notifications)];
    };

    // A cancellation that arrives while the event moves waits for the re-ask, so it is
    // applied after it and never overwritten with a stale "pending".
    [$notifications, $service] = $fresh();
    $blocked = false;
    $notifications->during = static function (VolunteerAssignment $current) use ($cancel, &$blocked): void {
        try {
            $cancel((int) $current->getId() === 1 ? 2 : 1);
        } catch (PDOException) {
            $blocked = true;
        }
    };
    Assert::same(2, $service->reaskForChangedOccurrence($occurrence));
    Assert::true($blocked, 'the overlapping cancellation waits for the locked rows');
    Assert::same('pending', $status(1));
    Assert::same('pending', $status(2));
    Assert::same(1, $cancel(2), 'the cancellation goes through once the re-ask is done');
    Assert::same('cancelled', $status(2));

    // A cancellation in flight holds its row: the re-ask waits, then leaves it alone.
    $reset();
    [$notifications, $service] = $fresh();
    $second->beginTransaction();
    $cancel(1);
    Assert::exception(static fn () => $service->reaskForChangedOccurrence($occurrence), Throwable::class);
    Assert::false($first->isInTransaction(), 'the failed re-ask rolls back its own transaction');
    $second->commit();
    [$notifications, $service] = $fresh();
    Assert::same(1, $service->reaskForChangedOccurrence($occurrence));
    Assert::same([2], $notifications->asked, 'a cancelled volunteer is not asked again');
    Assert::same('cancelled', $status(1));
    Assert::same('pending', $status(2));

    // Inside the event's save transaction, the re-ask commits or rolls back with it.
    $reset();
    [$notifications, $service] = $fresh();
    $first->beginTransaction();
    Assert::same(2, $service->reaskForChangedOccurrence($occurrence, $first));
    Assert::true($first->isInTransaction(), 'the caller still owns the transaction');
    $first->rollBack();
    Assert::same('accepted', $status(1));
    Assert::same('accepted', $status(2));
} finally {
    Propel::getServiceContainer()->closeConnections();
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
