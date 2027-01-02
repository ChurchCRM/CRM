<?php

declare(strict_types=1);

namespace Tests\Integration\Service;

use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\model\ChurchCRM\UserQuery;
use ChurchCRM\Service\PersonSignInService;
use ChurchCRM\Service\UserRoleService;
use DomainException;
use PDO;
use PHPUnit\Framework\TestCase;
use Propel\Runtime\Propel;
use Tests\Integration\Support\DatabaseFixture;
use Throwable;

/**
 * The last-administrator sign-in safeguard must serialize with itself and
 * with administrator role saves (#11119): two administrators disabling
 * each other's sign-in, or a disable racing a role removal, must not
 * leave nobody able to sign in as administrator. Each scenario holds the
 * first change uncommitted on this connection while a child process on a
 * second connection attempts the competing change; the child must wait
 * on the administrator role lock and then be refused from committed
 * state. Modeled on UserRoleLastAdminRaceTest.
 */
final class PersonSignInLastAdminRaceTest extends TestCase
{
    public function testCompetingDisableAndRoleRemovalWaitAndAreRefused(): void
    {
        $schema = DatabaseFixture::createSchema('person_signin_race');
        $db = DatabaseFixture::connect($schema);
        $this->seedTwoAdministrators($db);

        $con = Propel::getWriteConnection('default');
        $login = static fn (int $id): User => UserQuery::create()->findPk($id);

        // Disable vs disable: admin 2 disables admin 3 while admin 3 tries
        // to disable admin 2. Exactly one may succeed.
        $con->beginTransaction();
        (new PersonSignInService())->disable(PersonQuery::create()->findPk(3), $login(2), 'race test', $con);
        $child = $this->spawnChild($schema, 'disable');
        $this->assertChildWaits($child, 'competing disable');
        $con->commit();
        $out = $this->finishChild($child);
        self::assertStringContainsString('REFUSED 403', $out, 'second disable must be refused: ' . $out);
        self::assertSame(1, $this->disabledCount($db), 'exactly one administrator sign-in may be disabled');
        self::assertSame(3, $this->disabledPerson($db));

        // Disable vs role removal: admin 2 disables admin 3 while admin 3
        // tries to remove admin 2's administrator role.
        $this->resetSignInState($db);
        $con->beginTransaction();
        (new PersonSignInService())->disable(PersonQuery::create()->findPk(3), $login(2), 'race test', $con);
        $child = $this->spawnChild($schema, 'remove-role');
        $this->assertChildWaits($child, 'competing role removal');
        $con->commit();
        $out = $this->finishChild($child);
        self::assertStringContainsString('REFUSED', $out, 'role removal must be refused: ' . $out);
        self::assertSame(1, $this->disabledCount($db));
        self::assertSame(3, $this->disabledPerson($db));

        // Role removal vs disable: admin 2 removes admin 3's role while
        // admin 3 tries to disable admin 2's sign-in. The disable must
        // re-check the actor's authority under the lock and be refused.
        $this->resetSignInState($db);
        $con->beginTransaction();
        (new UserRoleService())->saveRoles($login(2), $login(3), [], $this->switches($login(3)), $con);
        $child = $this->spawnChild($schema, 'disable');
        $this->assertChildWaits($child, 'disable racing role removal');
        $con->commit();
        $out = $this->finishChild($child);
        self::assertStringContainsString('REFUSED 403', $out, 'disable by a demoted actor must be refused: ' . $out);
        self::assertSame(0, $this->disabledCount($db), 'no sign-in may be disabled by the demoted actor');
    }

    /** @return array<string, bool> */
    private function switches(User $user): array
    {
        return (new UserRoleService())->switchesOf($user);
    }

    private function disabledCount(PDO $db): int
    {
        return (int) $db->query('SELECT COUNT(*) FROM person_signin WHERE psi_per_ID IN (2, 3) AND psi_signin_disabled = 1')->fetchColumn();
    }

    private function disabledPerson(PDO $db): int
    {
        return (int) $db->query('SELECT psi_per_ID FROM person_signin WHERE psi_per_ID IN (2, 3) AND psi_signin_disabled = 1')->fetchColumn();
    }

    private function resetSignInState(PDO $db): void
    {
        // No person_signin row means sign-in is enabled.
        $db->exec('DELETE FROM person_signin WHERE psi_per_ID IN (2, 3)');
    }

    private function seedTwoAdministrators(PDO $db): void
    {
        $db->exec("INSERT INTO person_person (per_ID, per_FirstName, per_LastName, per_fam_ID) VALUES (2, 'Admin', 'Two', 1), (3, 'Admin', 'Three', 1)");
        $db->exec('INSERT INTO user_usr (usr_per_ID, usr_Password, usr_NeedPasswordChange, usr_LastLogin, usr_FailedLogins, usr_TwoFactorAuthSecret, usr_TwoFactorAuthRecoveryCodes, usr_IsOwner) SELECT per_ID, usr_Password, 0, usr_LastLogin, 0, NULL, NULL, 0 FROM person_person JOIN user_usr ON usr_per_ID = 1 WHERE per_ID IN (2, 3)');
        $db->exec('UPDATE user_usr SET usr_IsOwner = 0');
        $adminRole = (int) $db->query("SELECT rol_ID FROM role_rol WHERE rol_key = 'administrator'")->fetchColumn();
        self::assertGreaterThan(0, $adminRole, 'administrator role must be seeded by Install.sql');
        $db->exec('DELETE FROM user_role_ura');
        $stmt = $db->prepare('INSERT INTO user_role_ura (ura_usr_per_ID, ura_rol_ID) VALUES (2, ?), (3, ?)');
        $stmt->execute([$adminRole, $adminRole]);
        $this->resetSignInState($db);
    }

    /** @return array{0: resource, 1: array<int, resource>} */
    private function spawnChild(string $schema, string $scenario): array
    {
        $process = proc_open(
            [PHP_BINARY, __FILE__, 'child', $schema, $scenario],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($process, 'child process must start');

        return [$process, $pipes];
    }

    /** @param array{0: resource, 1: array<int, resource>} $child */
    private function assertChildWaits(array $child, string $what): void
    {
        usleep(700_000);
        $status = proc_get_status($child[0]);
        self::assertTrue($status['running'], $what . ' must wait on the administrator lock while the first change is uncommitted');
    }

    /** @param array{0: resource, 1: array<int, resource>} $child */
    private function finishChild(array $child): string
    {
        [$process, $pipes] = $child;
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        return $out . $err;
    }
}

if (($argv[1] ?? null) === 'child') {
    require dirname(__DIR__, 3) . '/vendor/autoload.php';
    DatabaseFixture::connect($argv[2]);
    $login = static fn (int $id): User => UserQuery::create()->findPk($id);
    try {
        if (($argv[3] ?? 'disable') === 'remove-role') {
            $roles = new UserRoleService();
            $roles->saveRoles($login(3), $login(2), [], $roles->switchesOf($login(2)));
            echo "REMOVED\n";
        } else {
            (new PersonSignInService())->disable(PersonQuery::create()->findPk(2), $login(3), 'race test');
            echo "DISABLED\n";
        }
    } catch (DomainException $e) {
        echo 'REFUSED ' . $e->getCode() . ' ' . $e->getMessage() . "\n";
    } catch (Throwable $e) {
        echo 'REFUSED ' . $e::class . ' ' . $e->getMessage() . "\n";
    }
}
