<?php

declare(strict_types=1);

use ChurchCRM\Bootstrapper;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

putenv('CHURCHCRM_ADMIN_PASSWORD');
Assert::null(Bootstrapper::operatorAdminPassword(), 'unset');

foreach (['empty' => '', 'blank' => " \t ", 'the seeded default' => 'changeme'] as $label => $value) {
    putenv('CHURCHCRM_ADMIN_PASSWORD=' . $value);
    Assert::null(Bootstrapper::operatorAdminPassword(), $label);
}

foreach (['Operator-Chosen-Admin-42', ' padded ', 'Changeme'] as $value) {
    putenv('CHURCHCRM_ADMIN_PASSWORD=' . $value);
    Assert::same($value, Bootstrapper::operatorAdminPassword(), 'kept exactly as the operator typed it');
}
