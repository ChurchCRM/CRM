<?php

namespace ChurchCRM\Utils;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Logging\PostHogLogHandler;
use ChurchCRM\Service\UpgradeService;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use Monolog\Processor\IntrospectionProcessor;
use Monolog\Processor\PsrLogMessageProcessor;

class LoggerUtils
{
    /** Log context flag: leave the request URL out of this record, for a URL that carries personal data. */
    public const OMIT_URL = 'omitUrl';

    /** Number of daily log files to retain before the oldest is deleted. */
    public const LOG_RETENTION_DAYS = 3;

    private static ?Logger $appLogger = null;
    private static ?RotatingFileHandler $appLogHandler = null;
    private static ?Logger $cspLogger = null;
    private static ?Logger $authLogger = null;
    private static ?Logger $slimLogger = null;
    private static ?RotatingFileHandler $authLogHandler = null;
    private static ?string $correlationId = null;

    public static function getCorrelationId(): ?string
    {
        if (empty(self::$correlationId)) {
            self::$correlationId = uniqid();
        }

        return self::$correlationId;
    }

    public static function getLogLevel(): Level
    {
        if (!SystemConfig::isInitialized()) {
            return Level::Info;
        }

        try {
            $level = SystemConfig::getValue('sLogLevel');
            return Level::tryFrom(intval($level)) ?? Level::Info;
        } catch (\Exception) {
            // Config not initialized (e.g., during setup) - use INFO level
            return Level::Info;
        }
    }

    public static function isDebugLogLevel(): bool
    {
        return self::getLogLevel() === Level::Debug;
    }

    /**
     * Get the log level as an integer value (for backward compatibility)
     * @return int The numeric log level value
     */
    public static function getLogLevelValue(): int
    {
        return self::getLogLevel()->value;
    }

    /**
     * Create a LineFormatter for all log levels.
     * The log viewer at /admin/system/logs filters by matching ".LEVEL" (e.g. ".INFO", ".WARNING")
     * in each line, which requires the standard Monolog LineFormatter output:
     *   [datetime] channel.LEVEL: message context extra
     * JsonFormatter breaks that filter, so LineFormatter is always used.
     * Stack traces are included only at DEBUG level for readability.
     */
    public static function createFormatter(): LineFormatter
    {
        $formatter = new LineFormatter(null, 'Y-m-d\TH:i:s.uP', false, true);
        $formatter->includeStacktraces(self::isDebugLogLevel());
        return $formatter;
    }

    /**
     * In the official Docker images the log files live inside the container layer, where
     * `docker compose logs` cannot see them and a replaced container loses them. So in a
     * container each logger also writes to stderr, which Docker collects. The files stay:
     * the System Logs page reads them. Outside a container nothing changes.
     */
    private static function pushContainerStreamHandler(Logger $logger, int $level): void
    {
        if (!UpgradeService::isContainerInstall()) {
            return;
        }

        try {
            $handler = new StreamHandler('php://stderr', $level);
            $handler->setFormatter(self::createFormatter());
            $logger->pushHandler($handler);
        } catch (\Throwable $e) {
            error_log('Failed to initialize container log stream: ' . $e->getMessage());
        }
    }

    public static function buildLogFilePath(string $type): string
    {
        try {
            $docRoot = SystemURLs::getDocumentRoot();
            if ($docRoot && is_dir($docRoot . '/logs') && is_writable($docRoot . '/logs')) {
                return $docRoot . '/logs/' . date('Y-m-d') . '-' . $type . '.log';
            }
        } catch (\Exception) {
            // Config not initialized or logs directory not accessible
        }
        
        // Fallback to temp directory
        return sys_get_temp_dir() . '/churchcrm-' . date('Y-m-d') . '-' . $type . '.log';
    }

    /**
     * Build a rotating log file base path for use with RotatingFileHandler.
     * The path MUST include the .log extension so that RotatingFileHandler's
     * getTimedFilename() preserves it, producing the standard YYYY-MM-DD-{type}.log
     * when combined with setFilenameFormat('{date}-{filename}', 'Y-m-d').
     */
    public static function buildRotatingLogBasePath(string $type): string
    {
        try {
            $docRoot = SystemURLs::getDocumentRoot();
            if ($docRoot && is_dir($docRoot . '/logs') && is_writable($docRoot . '/logs')) {
                return $docRoot . '/logs/' . $type . '.log';
            }
        } catch (\Exception) {
            // Config not initialized or logs directory not accessible
        }
        
        // Fallback to temp directory
        return sys_get_temp_dir() . '/churchcrm-' . $type . '.log';
    }

    public static function getSlimMVCLogger(): Logger
    {
        if (!self::$slimLogger instanceof Logger) {
            $slimLogger = new Logger('slim-app');
            
            // Use RotatingFileHandler for automatic daily rotation
            try {
                $handler = new RotatingFileHandler(self::buildRotatingLogBasePath('slim'), self::LOG_RETENTION_DAYS, self::getLogLevel()->value);
                $handler->setFilenameFormat('{date}-{filename}', 'Y-m-d');
                $handler->setFormatter(self::createFormatter());
                
                
                $slimLogger->pushHandler($handler);
                self::pushContainerStreamHandler($slimLogger, self::getLogLevel()->value);
            } catch (\Throwable $e) {
                // Fallback to error_log if file handler fails during initialization
                error_log('Failed to initialize Slim logger: ' . $e->getMessage());
            }
            
            // Add IntrospectionProcessor for automatic call context - use Emergency level to capture all levels
            $slimLogger->pushProcessor(new IntrospectionProcessor(Level::Emergency->value, ['ChurchCRM\\', 'Slim\\']));
            
            self::$slimLogger = $slimLogger;
        }

        return self::$slimLogger;
    }

    /**
     * @return Logger
     */
    public static function getAppLogger($level = null): ?Logger
    {
        if (!self::$appLogger instanceof Logger) {
            if ($level === null) {
                $level = self::getLogLevelValue();
            } elseif ($level instanceof Level) {
                $level = $level->value;
            }

            self::$appLogger = new Logger('defaultLogger');
            
            try {
                self::$appLogHandler = new RotatingFileHandler(self::buildRotatingLogBasePath('app'), self::LOG_RETENTION_DAYS, $level);
                self::$appLogHandler->setFilenameFormat('{date}-{filename}', 'Y-m-d');
                self::$appLogHandler->setFormatter(self::createFormatter());
                
                
                self::$appLogger->pushHandler(self::$appLogHandler);
                self::pushContainerStreamHandler(self::$appLogger, $level);
            } catch (\Throwable $e) {
                // Fallback to error_log if file handler fails during initialization
                error_log('Failed to initialize app logger: ' . $e->getMessage());
            }
            
            self::$appLogger->pushProcessor(new PsrLogMessageProcessor());
            
            // Add IntrospectionProcessor for automatic call context - use Emergency level to capture all levels
            self::$appLogger->pushProcessor(new IntrospectionProcessor(Level::Emergency->value, ['ChurchCRM\\']));
            
            self::$appLogger->pushProcessor(function (LogRecord $record): LogRecord {
                $context = $record->context;
                $omitUrl = ($context[self::OMIT_URL] ?? false) === true;
                unset($context[self::OMIT_URL]);

                return $record->with(context: $context, extra: array_merge($record->extra, [
                    'url'            => $omitUrl ? '' : ($_SERVER['REQUEST_URI'] ?? ''),
                    'remote_ip'      => $_SERVER['REMOTE_ADDR'] ?? '',
                    'correlation_id' => self::getCorrelationId(),
                ]));
            });

            // PostHog handler must be pushed after the file handler so file logging
            // is never affected if the PostHog handler encounters an error.
            self::$appLogger->pushHandler(new PostHogLogHandler());
        }

        return self::$appLogger;
    }

    private static function getCaller(): array
    {
        $callers = debug_backtrace();
        $call = [];
        if ($callers[5]) {
            $call = $callers[5];
        }

        return [
            'ContextClass'  => array_key_exists('class', $call) ? $call['class'] : '',
            'ContextMethod' => $call['function'],
        ];
    }

    /**
     * @return Logger
     */
    public static function getAuthLogger(): ?Logger
    {
        if (!self::$authLogger instanceof Logger) {
            self::$authLogger = new Logger('authLogger');
            
            try {
                // Use RotatingFileHandler for consistency with other loggers
                self::$authLogHandler = new RotatingFileHandler(self::buildRotatingLogBasePath('auth'), self::LOG_RETENTION_DAYS, self::getLogLevelValue());
                self::$authLogHandler->setFilenameFormat('{date}-{filename}', 'Y-m-d');
                
                // Use standard formatter to match other system logs
                self::$authLogHandler->setFormatter(self::createFormatter());
                
                
                self::$authLogger->pushHandler(self::$authLogHandler);
                self::pushContainerStreamHandler(self::$authLogger, self::getLogLevelValue());
            } catch (\Throwable $e) {
                // Fallback to error_log if file handler fails during initialization
                error_log('Failed to initialize auth logger: ' . $e->getMessage());
            }
            
            // Add IntrospectionProcessor for automatic call context - use Emergency level to capture all levels
            self::$authLogger->pushProcessor(new IntrospectionProcessor(Level::Emergency->value, ['ChurchCRM\\']));
            
            self::$authLogger->pushProcessor(function (LogRecord $record): LogRecord {
                $context = $record->context;
                $omitUrl = ($context[self::OMIT_URL] ?? false) === true;
                unset($context[self::OMIT_URL]);

                return $record->with(context: $context, extra: array_merge($record->extra, [
                    'url'            => $omitUrl ? '' : ($_SERVER['REQUEST_URI'] ?? ''),
                    'remote_ip'      => $_SERVER['REMOTE_ADDR'] ?? '',
                    'correlation_id' => self::getCorrelationId(),
                    'context'        => self::getCaller(),
                ]));
            });

            // NOTE: PostHogLogHandler is intentionally NOT added here.
            // The auth logger records failed login attempts and password resets
            // which contain raw usernames in the message — PII that must never
            // reach an external telemetry service.
        }

        return self::$authLogger;
    }

    public static function resetAppLoggerLevel(): void
    {
        // Called after DB initialisation so the real timezone and log level are now available.
        // The bootstrapper forces UTC (date_default_timezone_set('UTC')) before the loggers are
        // first created, but later reads sTimeZone from the DB and sets the correct local timezone.
        // Nulling the cached loggers here forces them to be recreated on next use with the correct
        // PHP default timezone, so that RotatingFileHandler names files and schedules rotation based
        // on local midnight rather than UTC midnight.
        self::$appLogger = null;
        self::$appLogHandler = null;
        self::$cspLogger = null;
        self::$authLogger = null;
        self::$slimLogger = null;
    }

    public static function getCSPLogger(): ?Logger
    {
        if (!self::$cspLogger instanceof Logger) {
            self::$cspLogger = new Logger('cspLogger');
            
            // Use RotatingFileHandler for automatic daily rotation and retention
            try {
                $handler = new RotatingFileHandler(self::buildRotatingLogBasePath('csp'), self::LOG_RETENTION_DAYS, self::getLogLevel()->value);
                $handler->setFilenameFormat('{date}-{filename}', 'Y-m-d');
                $handler->setFormatter(self::createFormatter());
                
                
                self::$cspLogger->pushHandler($handler);
                self::pushContainerStreamHandler(self::$cspLogger, self::getLogLevel()->value);
            } catch (\Throwable $e) {
                // Fallback to error_log if file handler fails during initialization
                error_log('Failed to initialize CSP logger: ' . $e->getMessage());
            }
            
            // Add IntrospectionProcessor for automatic call context - use Emergency level to capture all levels
            self::$cspLogger->pushProcessor(new IntrospectionProcessor(Level::Emergency->value, ['ChurchCRM\\']));
        }

        return self::$cspLogger;
    }
}
