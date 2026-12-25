<?php

namespace ChurchCRM\Service;

/**
 * An upgrade script found data it will not change on its own and stopped before altering the schema.
 * Unlike an interrupted script, it runs again on the next attempt, so repaired data lets the upgrade continue.
 */
class UpgradeDataRepairRequiredException extends \RuntimeException
{
}
