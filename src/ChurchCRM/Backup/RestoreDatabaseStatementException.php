<?php

namespace ChurchCRM\Backup;

class RestoreDatabaseStatementException extends \RuntimeException
{
    public const string OTHER_DATABASE = 'other database';
    public const string REPLACES_DATABASE = 'replaces database';
    public const string ROUTINES = 'routines';
    public const string DYNAMIC_SQL = 'dynamic sql';

    public function __construct(
        string $message,
        public readonly string $kind,
        public readonly string $backupDatabase = '',
        public readonly string $liveDatabase = '',
    ) {
        parent::__construct($message);
    }
}
