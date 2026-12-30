<?php

declare(strict_types=1);

use ChurchCRM\Slim\Middleware\ReadOnlySessionMiddleware;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

@session_start();
$_SESSION['user'] = 7;

$handler = new class implements RequestHandlerInterface {
    public int $status = -1;
    public mixed $seen = null;

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->status = session_status();
        $this->seen = $_SESSION['user'] ?? null;

        return new Response();
    }
};

(new ReadOnlySessionMiddleware())->process(new ServerRequest(), $handler);

Assert::same(PHP_SESSION_NONE, $handler->status);
Assert::same(7, $handler->seen);

(new ReadOnlySessionMiddleware())->process(new ServerRequest(), $handler);
Assert::same(PHP_SESSION_NONE, $handler->status);
