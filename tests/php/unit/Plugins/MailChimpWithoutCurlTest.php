<?php

/**
 * @phpIni disable_functions=curl_init
 */

declare(strict_types=1);

use ChurchCRM\Plugins\MailChimp\MailChimpPlugin;
use ChurchCRM\Utils\PhpCurl;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';
require_once APP_ROOT . '/plugins/core/mailchimp/src/MailChimpPlugin.php';

Assert::false(function_exists('curl_init'));

$result = (new MailChimpPlugin(APP_ROOT . '/plugins/core/mailchimp'))->testWithSettings([
    'apiKey' => 'test-us21',
]);

Assert::false($result['success']);
Assert::same(PhpCurl::requiredMessage(), $result['message']);
Assert::same('This needs the cURL PHP extension. Ask your web host to enable it.', $result['message']);
Assert::notContains('Invalid API key format', $result['message']);
