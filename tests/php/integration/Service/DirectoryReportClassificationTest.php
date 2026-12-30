<?php

declare(strict_types=1);

use ChurchCRM\Authentication\AuthenticationProviders\IAuthenticationProvider;
use ChurchCRM\Authentication\AuthenticationResult;
use ChurchCRM\Authentication\Requests\AuthenticationRequest;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\Service\DirectoryReportService;
use ChurchCRM\Utils\SQLUtils;
use Propel\Runtime\Connection\ConnectionFactory;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__, 2) . '/integration/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'directory_classification_test_' . bin2hex(random_bytes(6));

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

    $_SESSION['AuthenticationProvider'] = new class () implements IAuthenticationProvider {
        public function authenticate(AuthenticationRequest $AuthenticationRequest): AuthenticationResult
        {
            return new AuthenticationResult();
        }

        public function validateUserSessionIsActive(bool $updateLastOperationTimestamp): AuthenticationResult
        {
            return new AuthenticationResult();
        }

        public function getCurrentUser(): ?User
        {
            return (new User())->setPersonId(1)->setAdmin(true);
        }

        public function endSession(): void
        {
        }

        public function getPasswordChangeURL(): string
        {
            return '';
        }
    };

    // A person on their own, and a household in which one member has no classification.
    $db->exec("INSERT INTO family_fam (fam_ID, fam_Name, fam_DateEntered) VALUES (40, 'Berry', NOW())");
    $db->exec("INSERT INTO person_per (per_ID, per_FirstName, per_LastName, per_fam_ID, per_cls_ID, per_DateEntered) VALUES
        (41, 'Solo', 'Single', NULL, 1, NOW()),
        (42, 'Brianna', 'Berry', 40, 2, NOW()),
        (43, 'Salvador', 'Berry', 40, 0, NOW())");

    $printed = static function (array $show): array {
        $lines = [];
        foreach ((new DirectoryReportService())->entries(['cartIds' => [41, 42, 43], 'show' => ['address' => true] + $show]) as $entry) {
            foreach ($entry['lines'] as $line) {
                if (str_starts_with($line['text'], gettext('Classification') . ': ')) {
                    $lines[] = $line['text'];
                }
            }
        }
        sort($lines);

        return $lines;
    };

    Assert::same([], $printed([]));
    Assert::same([], $printed(['classification' => false]));
    Assert::same(['Classification: Member', 'Classification: Regular Attender'], $printed(['classification' => true]));

    // Member flag (#4615): defaults to " *", configurable, blank hides it.
    $names = static function (array $extra = []): array {
        $result = [];
        foreach ((new DirectoryReportService())->entries(['cartIds' => [41, 42, 43], 'show' => ['address' => true]] + $extra) as $entry) {
            $result[] = $entry['name'];
            foreach ($entry['lines'] as $line) {
                $result[] = $line['text'];
            }
        }

        return $result;
    };

    $defaultNames = $names();
    Assert::true(in_array('Single, Solo *', $defaultNames, true));
    Assert::true(in_array('Brianna', $defaultNames, true));
    Assert::true(in_array('Salvador', $defaultNames, true));

    $customNames = $names(['memberFlag' => ' (M)']);
    Assert::true(in_array('Single, Solo (M)', $customNames, true));
    Assert::true(in_array('Brianna', $customNames, true));

    $hiddenNames = $names(['memberFlag' => '']);
    Assert::true(in_array('Single, Solo', $hiddenNames, true));
    Assert::true(in_array('Brianna', $hiddenNames, true));
} finally {
    unset($_SESSION['AuthenticationProvider']);
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
