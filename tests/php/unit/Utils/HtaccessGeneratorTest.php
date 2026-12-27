<?php

declare(strict_types=1);

use ChurchCRM\Utils\HtaccessGenerator;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$docRoot = sys_get_temp_dir() . '/crm-htaccess-' . bin2hex(random_bytes(6));
mkdir($docRoot . '/api', 0777, true);
mkdir($docRoot . '/broken', 0777, true);
file_put_contents($docRoot . '/.htaccess', "RewriteEngine On\nRewriteRule ^ index.php [L]\n");
file_put_contents($docRoot . '/api/.htaccess', "RewriteEngine On\nRewriteRule ^ index.php [L]\n");
// No newline after RewriteEngine On, so RewriteBase has nowhere to go.
file_put_contents($docRoot . '/broken/.htaccess', 'RewriteEngine On');

$failed = HtaccessGenerator::generateAll('/crm', $docRoot);

Assert::same(['broken/.htaccess'], $failed, 'a file that could not be updated is returned, relative to the document root');
Assert::contains("RewriteBase /crm\n", (string) file_get_contents($docRoot . '/.htaccess'));
Assert::contains("RewriteBase /crm/api\n", (string) file_get_contents($docRoot . '/api/.htaccess'));

file_put_contents($docRoot . '/broken/.htaccess', "RewriteEngine On\n");
Assert::same([], HtaccessGenerator::generateAll('/crm', $docRoot), 'nothing is returned when every file is updated');

Assert::same([], HtaccessGenerator::generateAll('/crm', $docRoot . '/missing'), 'a missing document root is skipped');

chmod($docRoot . '/api/.htaccess', 0444);
putenv('CHURCHCRM_CONTAINER=1');
Assert::same([], HtaccessGenerator::generateAll('', $docRoot), 'a container at the site root needs no RewriteBase');
Assert::contains("RewriteBase /crm/api\n", (string) file_get_contents($docRoot . '/api/.htaccess'));
Assert::same(['api/.htaccess'], HtaccessGenerator::generateAll('/other', $docRoot), 'a container in a subfolder still reports the files it could not update');
putenv('CHURCHCRM_CONTAINER');
