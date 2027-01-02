<?php

declare(strict_types=1);

use ChurchCRM\Backup\BackupJob;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\LoggerUtils;
use ChurchCRM\Utils\SQLUtils;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__) . '/bootstrap.php';

// Receipts live in the database, so a backup restored on a clean install returns the same bytes.
(new ReflectionProperty(LoggerUtils::class, 'appLogger'))->setValue(null, new Logger('test', [new NullHandler()]));
SystemURLs::init('', [], APP_ROOT);
$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
$admin = new PDO($dsn, $user, $password, $options);
$source = 'receipt_source_' . bin2hex(random_bytes(6));
$clean = $source . '_clean';
$dump = sys_get_temp_dir() . "/$source.sql";

$connect = static function (string $name) use ($admin, $dsn, $user, $password, $options): PDO {
    $admin->exec("CREATE DATABASE `$name`");
    $db = new PDO($dsn . ';dbname=' . $name, $user, $password, $options);
    SQLUtils::sqlImport(APP_ROOT . '/mysql/install/Install.sql', $db);

    return $db;
};
$receipts = static fn (PDO $db): array => $db->query(
    'SELECT ercp_Name, ercp_Size, SHA2(ercp_Content, 256) FROM expense_receipt_ercp ORDER BY ercp_ID'
)->fetchAll(PDO::FETCH_NUM);

try {
    $db = $connect($source);
    $db->exec("INSERT INTO expense_exp (exp_ID, exp_Date, exp_Payee, exp_ecat_ID, exp_Amount, exp_CreatedDate, exp_EnteredBy) VALUES (1, '2026-06-15', 'Utility', 1, 12.50, NOW(), 1)");
    $insert = $db->prepare('INSERT INTO expense_receipt_ercp (ercp_exp_ID, ercp_Name, ercp_Type, ercp_Size, ercp_Content) VALUES (1, ?, ?, ?, ?)');
    // The largest receipts the app accepts, every byte value, and a name the import splitter could misread.
    $contents = [random_bytes(5 * 1024 * 1024), random_bytes(5 * 1024 * 1024), "%PDF-1.4\n';\\\0--#/*"];
    foreach ($contents as $index => $content) {
        $insert->execute(["receipt $index; -- it's #1 é.pdf", 'application/pdf', strlen($content), $content]);
    }

    // The backup takes its lock through Propel.
    $container = Propel::getServiceContainer();
    $container->setAdapterClass('default', 'mysql');
    $manager = new ConnectionManagerSingle('default');
    $manager->setConfiguration(['dsn' => $dsn . ';dbname=' . $source, 'user' => $user, 'password' => $password]);
    $container->setConnectionManager($manager);
    $container->setDefaultDatasource('default');

    BackupJob::dumpDatabase($dsn . ';dbname=' . $source, $user, $password, $dump);
    $restored = $connect($clean);
    SQLUtils::sqlImport($dump, $restored);

    Assert::count(3, $receipts($restored));
    Assert::same($receipts($db), $receipts($restored));
    $stored = $restored->query('SELECT ercp_Content FROM expense_receipt_ercp ORDER BY ercp_ID')->fetchAll(PDO::FETCH_COLUMN);
    Assert::true($stored === $contents, 'The restored receipts hold the same bytes');
} finally {
    @unlink($dump);
    $admin->exec("DROP DATABASE IF EXISTS `$source`");
    $admin->exec("DROP DATABASE IF EXISTS `$clean`");
}
