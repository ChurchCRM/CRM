<?php

declare(strict_types=1);

use ChurchCRM\Service\DatabaseVersionService;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$supported = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/supported-databases.json'), true);
Assert::same(DatabaseVersionService::MIN_MYSQL, $supported['mysql'], 'the minimum matches supported-databases.json');
Assert::same(DatabaseVersionService::MIN_MARIADB, $supported['mariadb']);

// Below the minimum: install and upgrade stop, and the security-risk warning does not apply.
Assert::false(DatabaseVersionService::check('5.7.44')['allowed']);
Assert::false(DatabaseVersionService::check('5.7.44')['supported']);
Assert::null(DatabaseVersionService::getSecurityRiskMessage('5.7.44', true));
Assert::contains('Your database (MySQL 5.7.44) is older than ChurchCRM can install or upgrade', DatabaseVersionService::getBlockMessage('5.7.44', true));
Assert::contains('MySQL 8.0', DatabaseVersionService::getBlockMessage('5.7.44', true));
// Without a signed-in visitor (no session in tests), the engine and version stay out of the message.
Assert::notContains('5.7.44', DatabaseVersionService::getBlockMessage('5.7.44'));
Assert::contains('Your database is older than ChurchCRM', DatabaseVersionService::getBlockMessage('5.7.44'));
Assert::contains('MariaDB 10.6', DatabaseVersionService::getBlockMessage('5.7.44', true));
Assert::contains('unchanged', DatabaseVersionService::getBlockMessage('5.7.44', true));
Assert::contains('Ask your host for MySQL 8.4+ or MariaDB 10.11+, the recommended versions.', DatabaseVersionService::getBlockMessage('5.7.44', true));

Assert::false(DatabaseVersionService::check('7.9.0')['allowed']);
Assert::null(DatabaseVersionService::getSecurityRiskMessage('7.9.0', true));
Assert::contains('MySQL 7.9.0', DatabaseVersionService::getBlockMessage('7.9.0', true));

Assert::false(DatabaseVersionService::check('10.5.29-MariaDB')['allowed']);
Assert::false(DatabaseVersionService::check('10.5.29-MariaDB')['supported']);
Assert::null(DatabaseVersionService::getSecurityRiskMessage('10.5.29-MariaDB', true));
Assert::contains('Your database (MariaDB 10.5.29) is older than ChurchCRM can install or upgrade', DatabaseVersionService::getBlockMessage('10.5.29-MariaDB', true));
Assert::false(DatabaseVersionService::check('10.5.99-MariaDB')['allowed']);

// The required version itself is allowed, and still warns until the supported floor.
Assert::true(DatabaseVersionService::check('8.0.0')['allowed']);
Assert::false(DatabaseVersionService::check('8.0.0')['supported']);
Assert::null(DatabaseVersionService::getBlockMessage('8.0.0', true));
Assert::contains('Your database (MySQL 8.0.0) is a security risk', DatabaseVersionService::getSecurityRiskMessage('8.0.0', true));

Assert::true(DatabaseVersionService::check('8.0.36')['allowed']);
Assert::false(DatabaseVersionService::check('8.0.36')['supported'], 'MySQL 8.0 is below the supported floor');
Assert::null(DatabaseVersionService::getBlockMessage('8.0.36', true));
Assert::contains('MariaDB 10.11+ or MySQL 8.4+', DatabaseVersionService::getSecurityRiskMessage('8.0.36', true));

Assert::true(DatabaseVersionService::check('8.3.0')['allowed']);
Assert::false(DatabaseVersionService::check('8.3.0')['supported']);
Assert::null(DatabaseVersionService::getBlockMessage('8.3.0', true));
Assert::contains('is a security risk', DatabaseVersionService::getSecurityRiskMessage('8.3.0', true));

Assert::true(DatabaseVersionService::check('10.6.0-MariaDB')['allowed']);
Assert::false(DatabaseVersionService::check('10.6.0-MariaDB')['supported']);
Assert::null(DatabaseVersionService::getBlockMessage('10.6.0-MariaDB', true));
Assert::contains('Your database (MariaDB 10.6.0) is a security risk', DatabaseVersionService::getSecurityRiskMessage('10.6.0-MariaDB', true));

Assert::true(DatabaseVersionService::check('10.6.18-MariaDB')['allowed']);
Assert::false(DatabaseVersionService::check('10.6.18-MariaDB')['supported'], 'MariaDB 10.6 is below the supported floor');
Assert::null(DatabaseVersionService::getBlockMessage('10.6.18-MariaDB', true));
Assert::contains('Your database (MariaDB 10.6.18) is a security risk', DatabaseVersionService::getSecurityRiskMessage('10.6.18-MariaDB', true));
Assert::contains('MariaDB 10.11+ or MySQL 8.4+', DatabaseVersionService::getSecurityRiskMessage('10.6.18-MariaDB', true));

Assert::true(DatabaseVersionService::check('10.10.7-MariaDB')['allowed']);
Assert::false(DatabaseVersionService::check('10.10.7-MariaDB')['supported']);
Assert::null(DatabaseVersionService::getBlockMessage('10.10.7-MariaDB', true));
Assert::contains('is a security risk', DatabaseVersionService::getSecurityRiskMessage('10.10.7-MariaDB', true));

// Supported floor and newer: allowed, supported, and silent.
Assert::true(DatabaseVersionService::check('8.4.0')['allowed']);
Assert::true(DatabaseVersionService::check('8.4.0')['supported'], 'MySQL 8.4 is supported');
Assert::null(DatabaseVersionService::getBlockMessage('8.4.0', true));
Assert::null(DatabaseVersionService::getSecurityRiskMessage('8.4.0', true));
Assert::true(DatabaseVersionService::check('8.4.1-0ubuntu0.24.04.1')['supported'], 'a distribution suffix is ignored');
Assert::true(DatabaseVersionService::check('10.11.0-MariaDB')['allowed']);
Assert::true(DatabaseVersionService::check('10.11.0-MariaDB')['supported'], 'MariaDB 10.11 is supported');
Assert::null(DatabaseVersionService::getBlockMessage('10.11.0-MariaDB', true));
Assert::null(DatabaseVersionService::getSecurityRiskMessage('11.4.2-MariaDB', true));

Assert::same('MariaDB', DatabaseVersionService::check('5.5.5-10.11.19-MariaDB-ubu2204')['engine'], 'the 5.5.5- compatibility prefix is stripped');
Assert::same('10.11.19', DatabaseVersionService::check('5.5.5-10.11.19-MariaDB-ubu2204')['version']);
Assert::true(DatabaseVersionService::check('5.5.5-10.11.19-MariaDB-ubu2204')['allowed']);
Assert::false(DatabaseVersionService::check('5.5.5-10.5.29-MariaDB')['allowed'], 'the compatibility prefix is not the server version');

$unreadable = DatabaseVersionService::check('Could not obtain DB Server Version');
Assert::true($unreadable['supported'], 'an unreadable version does not warn');
Assert::true($unreadable['allowed'], 'an unreadable version does not block');
Assert::same('', $unreadable['engine']);
Assert::same('', $unreadable['version']);
Assert::null(DatabaseVersionService::getSecurityRiskMessage('Could not obtain DB Server Version', true));
Assert::null(DatabaseVersionService::getBlockMessage('Could not obtain DB Server Version', true));
