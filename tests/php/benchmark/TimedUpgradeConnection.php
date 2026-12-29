<?php

declare(strict_types=1);

use Propel\Runtime\Connection\ConnectionWrapper;

/**
 * Times each statement a PHP upgrade file runs through Propel, so the report
 * lists them like the statements of an SQL upgrade file.
 */
final class TimedUpgradeConnection extends ConnectionWrapper
{
    private ?string $script = null;
    private int $statement = 0;

    public function timeScript(?string $script): void
    {
        $this->script = $script;
        $this->statement = 0;
        $this->setLogMethods([]);
        $this->useDebug($script !== null);
    }

    #[\Override]
    public function callUserFunctionWithLogging(callable $callback, ?array $args, string $sqlForLog)
    {
        $started = hrtime(true);
        try {
            return parent::callUserFunctionWithLogging($callback, $args, $sqlForLog);
        } finally {
            if ($this->script !== null) {
                printf("STATEMENT\t%s\t%d\t%.6f\t%s\n", $this->script, ++$this->statement, (hrtime(true) - $started) / 1e9, summarize($sqlForLog));
            }
        }
    }
}
