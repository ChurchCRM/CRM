<?php

use Propel\Runtime\Propel;

$legacyTableCount = (int) Propel::getConnection()->query(
    "SELECT COUNT(*) FROM information_schema.TABLES
     WHERE TABLE_SCHEMA = DATABASE()
       AND TABLE_NAME IN ('volunteeropportunity_vol', 'person2volunteeropp_p2vo')"
)->fetchColumn();

if ($legacyTableCount === 2) {
    // The conversion uses current ORM models. Retry with their schema in place
    // when the original conversion rolled back and kept the legacy tables.
    require __DIR__ . '/7.8.6-volunteer-v1-removal.php';
}
