<?php

declare(strict_types=1);

use ChurchCRM\Slim\SlimUtils;
use ChurchCRM\Utils\LoggerUtils;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Propel\Runtime\Exception\PropelException;
use Slim\Exception\HttpNotFoundException;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

const GENERIC_ERROR = 'An error occurred. Please contact your system administrator.';
const GENERIC_DB_ERROR = 'A database error occurred. Please contact your system administrator.';
const CONFLICT_ERROR = 'Someone else changed these records at the same time, so nothing was saved. Try again.';

$conflict = static function (int $code): PropelException {
    $cause = new PDOException('SQLSTATE[HY000]: General error');
    $cause->errorInfo = ['HY000', $code, 'try restarting transaction'];

    return new PropelException('Unable to execute statement', 0, $cause);
};

$mustRedact = [
    'bare credential assignment'              => 'password=hunter2',
    'credential name with colon'              => 'api_key: short-secret',
    'quoted JSON key, no whitespace'          => '{"password":"hunter2"}',
    'quoted JSON key, short api_key value'    => '{"api_key":"short-secret"}',
    'quoted key with spaces around the colon' => '{ "secret" : "s3cr3t" }',
    'single-quoted PHP array key'             => "['token' => 'abc123']",
    'Authorization header'                    => 'Authorization: Bearer abc.def.ghi',
    'DSN fragment'                            => 'mysql:host=db;dbname=churchcrm;user=crm',
    'credentials embedded in a URL'           => 'https://crm:hunter2@db.example.com/churchcrm',
    'PEM key material'                        => "-----BEGIN RSA PRIVATE KEY-----\nMIIEow",
    'JSON Web Token'                          => 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxIn0.abcdefghijk',
    'URL-safe opaque token (40 chars)'        => 'key ' . str_repeat('a1B2', 10) . ' was rejected',
    'AWS secret key split by slashes'         => 'bad signature for wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
    'standard base64 with lowercase runs'     => 'ABCDE/abcde/FGHIJ/KLMNO/PQRST/UVWXY/01234/56789=',
    'standard base64 with plus and padding'   => 'blob dGhpcyBpcyBhIHNlY3JldCB2YWx1ZQ==+abcdefghij/KLMNO=',
    'complete IPv4 address'                   => 'Connection to 10.0.12.34 refused',
];

foreach ($mustRedact as $label => $message) {
    Assert::true(SlimUtils::containsSensitiveValue($message), $label);
}

$mustRemainReadable = [
    'User not found',
    'Volunteer opportunity not found',
    'Ghostwriter field is required',
    'Value must be between 1.5 and 3.5',
    'password must be at least 8 characters',
    'Password is required',
    'Invalid login or password',
    'The token has expired',
    'Username must be unique',
    'Host is unreachable',
    'Version 7.7.0 requires PHP 8.4',
    'Person 1234 is not a member of family 56',
];

foreach ($mustRemainReadable as $message) {
    Assert::false(SlimUtils::containsSensitiveValue($message), $message);
}

$request = (new ServerRequestFactory())->createServerRequest('GET', '/api/user/1/setting/theme');

$sanitized = [
    'generic exception carrying serialized credentials' => [
        new RuntimeException('{"password":"hunter2"}'),
        GENERIC_ERROR,
    ],
    'generic exception carrying standard base64' => [
        new RuntimeException('ABCDE/abcde/FGHIJ/KLMNO/PQRST/UVWXY/01234/56789='),
        GENERIC_ERROR,
    ],
    'generic exception with an ordinary message' => [
        new RuntimeException('User not found'),
        'User not found',
    ],
    'ORM exception collapses to the database message' => [
        new PropelException('Unable to execute INSERT statement [INSERT INTO events_event (event_title) VALUES (:p0)]'),
        GENERIC_DB_ERROR,
    ],
    'PDO exception collapses to the database message' => [
        new PDOException('SQLSTATE[22001]: String data, right truncated'),
        GENERIC_DB_ERROR,
    ],
    'HTTP exception message is intentionally user-facing' => [
        new HttpNotFoundException($request, 'User not found'),
        'User not found',
    ],
    'changed-since-read conflict asks to try again' => [$conflict(1020), CONFLICT_ERROR],
    'deadlock asks to try again' => [$conflict(1213), CONFLICT_ERROR],
    'other database error stays generic' => [$conflict(1062), GENERIC_DB_ERROR],
];

foreach ($sanitized as $label => [$exception, $expected]) {
    $actual = SlimUtils::sanitizeErrorMessage($exception);
    Assert::same($expected, $actual, "sanitizeErrorMessage: {$label}");
}

$payload = SlimUtils::buildErrorPayload('User not found', 404);
Assert::same(['success' => false, 'message' => 'User not found', 'error' => 'User not found', 'code' => 404], $payload);

$withExtra = SlimUtils::buildErrorPayload('Not found', 404, ['request' => ['method' => 'GET', 'path' => '/api/x']]);
Assert::same(['method' => 'GET', 'path' => '/api/x'], $withExtra['request']);
Assert::same($withExtra['message'], $withExtra['error']);

$spoofed = SlimUtils::buildErrorPayload('Real message', 500, [
    'message' => 'spoofed',
    'error' => 'spoofed',
    'code' => 200,
    'success' => true,
]);
Assert::false($spoofed['success']);
Assert::same('Real message', $spoofed['message']);
Assert::same('Real message', $spoofed['error']);
Assert::same(500, $spoofed['code']);

$logger = LoggerUtils::getAppLogger();
$logged = new TestHandler(bubble: false);
$logger->pushHandler($logged);
try {
    $rendered = SlimUtils::renderErrorJSON(new Response(), '{"api_key":"short-secret"}', [], 500);
    $body = json_decode((string) $rendered->getBody(), true);
    Assert::same(500, $rendered->getStatusCode());
    Assert::same(['success' => false, 'message' => GENERIC_ERROR, 'error' => GENERIC_ERROR, 'code' => 500], $body);
    Assert::notContains('short-secret', (string) $rendered->getBody());
    Assert::true($logged->hasError('API request failed'));
    Assert::same(GENERIC_ERROR, $logged->getRecords()[0]->context['response']);
    Assert::count(1, $logged->getRecords());
    $logged->clear();

    $rendered = SlimUtils::renderErrorJSON(new Response(), 'User not found', [], 404);
    $body = json_decode((string) $rendered->getBody(), true);
    Assert::same(404, $rendered->getStatusCode());
    Assert::same('User not found', $body['message']);
    Assert::same(404, $body['code']);
    Assert::true($logged->hasInfo('User not found'));
    Assert::count(1, $logged->getRecords());
    $logged->clear();

    $rendered = SlimUtils::renderErrorJSON(new Response(), 'Failed to delete pledge', [], 500, $conflict(1020));
    Assert::same(409, $rendered->getStatusCode());
    Assert::same(CONFLICT_ERROR, json_decode((string) $rendered->getBody(), true)['message']);
    $logged->clear();

    $errorMiddleware = AppFactory::create()->addErrorMiddleware(false, true, true);
    SlimUtils::registerDefaultJsonErrorHandler($errorMiddleware);
    $handleError = $errorMiddleware->getDefaultErrorHandler();
    $rendered = $handleError($request, $conflict(1020), false, true, true);
    Assert::same(409, $rendered->getStatusCode());
    Assert::same(CONFLICT_ERROR, json_decode((string) $rendered->getBody(), true)['message']);
    $logged->clear();

    $cases = [
        404 => [new HttpNotFoundException($request, 'User not found'), Level::Info],
        500 => [new RuntimeException('User not found'), Level::Error],
    ];

    foreach ($cases as $status => [$exception, $level]) {
        $rendered = $handleError($request, $exception, false, true, true);
        $body = json_decode((string) $rendered->getBody(), true);
        Assert::same($status, $rendered->getStatusCode());
        Assert::same('User not found', $body['message']);
        Assert::same($status, $body['code']);
        Assert::count(1, $logged->getRecords());
        Assert::same($level, $logged->getRecords()[0]->level);
        Assert::same('Uncaught exception', $logged->getRecords()[0]->message);
        Assert::same('User not found', $logged->getRecords()[0]->context['exception']->getMessage());
        $logged->clear();
    }
} finally {
    $logger->popHandler();
}
