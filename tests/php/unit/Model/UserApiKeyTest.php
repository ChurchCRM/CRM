<?php

declare(strict_types=1);

use ChurchCRM\model\ChurchCRM\Map\UserTableMap;
use ChurchCRM\model\ChurchCRM\User;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$user = new User();
$key = $user->issueApiKey();

Assert::same(User::hashApiKey($key), $user->getApiKey(), 'Only the hash of the issued key is stored');
Assert::notSame($key, $user->getApiKey(), 'The stored value is not the key');
Assert::false(str_contains((string) $user->getApiKey(), $key), 'The stored value does not contain the key');
Assert::same(substr($key, 0, 8), $user->getApiKeyPrefix(), 'The display prefix is the first 8 characters of the key');

$second = new User();
Assert::notSame($key, $second->issueApiKey(), 'Two issued keys differ');
Assert::notSame($user->getApiKey(), $second->getApiKey(), 'Two issued keys have different hashes');

Assert::same(User::hashApiKey('abc'), User::hashApiKey('abc'), 'Hashing is deterministic');
Assert::notSame('abc', User::hashApiKey('abc'), 'The hash differs from the key');
Assert::same(hash('sha256', 'abc'), User::hashApiKey('abc'), 'The hash is lowercase hex SHA-256, as the upgrade script writes with SHA2()');

$keyless = new User();
$keyless->setNew(false);
$keyless->resetModified();
$keyless->updatePassword('correct horse');
Assert::null($keyless->getApiKey(), 'A password change leaves no key');
Assert::true($keyless->isColumnModified(UserTableMap::COL_USR_APIKEY), 'A password change writes the key column even when the loaded user had no key');
Assert::true($keyless->isColumnModified(UserTableMap::COL_USR_APIKEYPREFIX), 'A password change writes the prefix column even when the loaded user had no key');
