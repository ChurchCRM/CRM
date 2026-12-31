<?php

declare(strict_types=1);

use ChurchCRM\Utils\SQLUtils;
use Tester\Assert;

require dirname(__DIR__, 2) . '/integration/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'family_save_geocode_' . bin2hex(random_bytes(6));
$temp = sys_get_temp_dir() . '/crm-family-geocode-' . bin2hex(random_bytes(6));
mkdir($temp, 0700);
$listener = stream_socket_server('tcp://127.0.0.1:0');
$portNumber = (int) substr(strrchr(stream_socket_get_name($listener, false), ':'), 1);
fclose($listener);
$server = null;

// Saves a new family through the editor's service with a provider that answers only once "release" exists.
file_put_contents($temp . '/router.php', '<?php
const TEMP = ' . var_export($temp, true) . ';
const DSN = ' . var_export($dsn . ';dbname=' . $schema, true) . ';
const DB_USER = ' . var_export($user, true) . ';
const DB_PASSWORD = ' . var_export($password, true) . ';
const ROOT = ' . var_export(APP_ROOT, true) . ';
' . <<<'PHP'
require ROOT . '/vendor/autoload.php';

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\model\ChurchCRM\UserQuery;
use ChurchCRM\Service\FamilyService;
use ChurchCRM\Service\Geocoding\GeocodeOutcome;
use ChurchCRM\Service\Geocoding\GeocoderChain;
use ChurchCRM\Service\Geocoding\GeocodeResult;
use ChurchCRM\Service\Geocoding\GeocoderProviderInterface;
use ChurchCRM\Utils\AfterResponse;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;

final class HeldProvider implements GeocoderProviderInterface
{
    public function getName(): string
    {
        return 'Held';
    }

    public function supports(?string $country): bool
    {
        return true;
    }

    public function geocode(string $street, ?string $city, ?string $state, ?string $zip, ?string $country, int $timeoutSeconds = 10): GeocodeOutcome
    {
        touch(TEMP . '/asked');
        for ($i = 0; $i < 250 && !is_file(TEMP . '/release'); $i++) {
            usleep(20000);
            clearstatcache();
        }

        return GeocodeOutcome::found(new GeocodeResult(40.7484, -73.9857, 'Held'));
    }
}

$container = Propel::getServiceContainer();
$container->setAdapterClass('default', 'mysql');
$manager = new ConnectionManagerSingle('default');
$manager->setConfiguration(['dsn' => DSN, 'user' => DB_USER, 'password' => DB_PASSWORD]);
$container->setConnectionManager($manager);
$container->setDefaultDatasource('default');
require ROOT . '/ChurchCRM/Config/PropelDatabaseMap.php';
SystemURLs::init('', ['http://localhost/'], ROOT);
SystemConfig::init();
(new ReflectionProperty(GeocoderChain::class, 'resolved'))->setValue(null, ['Nominatim' => [new HeldProvider()]]);

if ($_SERVER['REQUEST_URI'] === '/disabled') {
    SystemConfig::setValue(GeocoderChain::CONFIG_KEY, '');
    $family = (new Family())
        ->setName('Manual pin')
        ->setDateEntered(new DateTimeImmutable())
        ->setAddress1('Main Street')
        ->setLatitude(1.5)
        ->setLongitude(2.5);
    $family->save();
    $success = (new FamilyService())->autoGeocodeFamily($family);
    $family->reload();
    echo json_encode([$success, (float) $family->getLatitude(), (float) $family->getLongitude()]);
    return;
}

$fields = array_fill_keys(['address2', 'secondAddress1', 'secondAddress2', 'secondCity', 'secondState', 'secondZip', 'secondCountry', 'homePhone', 'externalId'], '')
    + ['name' => 'Held', 'address1' => '350 5th Avenue', 'city' => 'New York', 'state' => 'NY', 'zip' => '10118', 'country' => 'US',
        'secondIsMailing' => false, 'sendNewsletter' => false, 'envelope' => 0, 'weddingDate' => null, 'latitude' => null, 'longitude' => null];
$saved = (new FamilyService())->saveRecord(null, $fields, [], [], UserQuery::create()->findOne());
AfterResponse::defer(static fn () => touch(TEMP . '/done'));
echo 'saved:' . $saved['family']->getId();
PHP);

$waitFor = static function (string $file) use ($temp): void {
    for ($i = 0; $i < 500; $i++) {
        clearstatcache();
        if (is_file($temp . '/' . $file)) {
            return;
        }
        usleep(20000);
    }
    throw new RuntimeException("Timed out waiting for $file");
};

try {
    $admin->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $db = new PDO($dsn . ';dbname=' . $schema, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    SQLUtils::sqlImport(APP_ROOT . '/mysql/install/Install.sql', $db);

    $log = ['file', $temp . '/server.log', 'a'];
    $server = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', '-S', '127.0.0.1:' . $portNumber, $temp . '/router.php'], [0 => ['pipe', 'r'], 1 => $log, 2 => $log], $pipes);
    for ($attempt = 0; $attempt < 100; $attempt++) {
        $socket = @fsockopen('127.0.0.1', $portNumber);
        if ($socket) {
            fclose($socket);
            break;
        }
        usleep(20000);
    }

    // Saves a family, runs $meanwhile while its lookup is held, and returns the coordinates stored at the end.
    $save = static function (?string $meanwhile) use ($temp, $db, $portNumber, $waitFor): array {
        array_map(unlink(...), array_filter([$temp . '/asked', $temp . '/release', $temp . '/done'], is_file(...)));
        $curl = curl_init('http://127.0.0.1:' . $portNumber . '/');
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_PROXY => '']);
        $body = (string) curl_exec($curl);
        Assert::match('saved:%d%', $body);
        $id = (int) substr($body, 6);
        $coordinates = static fn (): array => $db->query("SELECT fam_Latitude, fam_Longitude FROM family_fam WHERE fam_ID = $id")->fetch(PDO::FETCH_NUM);
        Assert::same([null, null], $coordinates(), 'The response does not wait for the lookup');

        $waitFor('asked');
        if ($meanwhile !== null) {
            $db->exec("UPDATE family_fam SET $meanwhile WHERE fam_ID = $id");
        }
        touch($temp . '/release');
        $waitFor('done');

        return array_map(static fn ($value): ?float => $value === null ? null : (float) $value, $coordinates());
    };

    Assert::same([40.7484, -73.9857], $save(null), 'The deferred lookup fills in the coordinates');
    Assert::same([null, null], $save("fam_Address1 = '1 Other Street'"), 'An answer for the old address is dropped');
    Assert::same([1.5, 2.5], $save('fam_Latitude = 1.5, fam_Longitude = 2.5'), 'Coordinates entered meanwhile are kept');
    $disabled = curl_init('http://127.0.0.1:' . $portNumber . '/disabled');
    curl_setopt_array($disabled, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_PROXY => '']);
    Assert::same([false, 1.5, 2.5], json_decode((string) curl_exec($disabled), true, flags: JSON_THROW_ON_ERROR), 'Geocoding off preserves a manual pin even with an incomplete address');
} catch (Throwable $e) {
    fwrite(STDERR, (string) @file_get_contents($temp . '/server.log'));
    throw $e;
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
    array_map(unlink(...), glob($temp . '/*') ?: []);
    rmdir($temp);
}
