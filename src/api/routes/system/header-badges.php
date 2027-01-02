<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\Service\HeaderBadgeService;
use ChurchCRM\Slim\Middleware\ReadOnlySessionMiddleware;
use ChurchCRM\Slim\SlimUtils;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Any signed-in staff user. Counts the user may not see are null.
 *
 * @OA\Get(
 *     path="/header/badges",
 *     summary="Every count the page header and sidebar show, in one request",
 *     tags={"System"},
 *     security={{"ApiKeyAuth":{}}},
 *     @OA\Parameter(name="date", in="query", required=false, description="The browser's local date (YYYY-MM-DD) for the calendar counters", @OA\Schema(type="string", format="date")),
 *     @OA\Response(response=200, description="Badge counts",
 *         @OA\JsonContent(
 *             @OA\Property(property="cart", type="array", @OA\Items(type="integer"), description="Person ids in the cart"),
 *             @OA\Property(property="events", type="object",
 *                 @OA\Property(property="Birthdays", type="integer"),
 *                 @OA\Property(property="Anniversaries", type="integer"),
 *                 @OA\Property(property="Events", type="integer")),
 *             @OA\Property(property="openDeposits", type="integer", nullable=true),
 *             @OA\Property(property="expensesWaiting", type="integer", nullable=true, description="Expense requests to review or pay"),
 *             @OA\Property(property="activeFundraisers", type="integer", nullable=true),
 *             @OA\Property(property="selfRegister", type="object",
 *                 @OA\Property(property="count", type="integer"),
 *                 @OA\Property(property="approved", type="integer"),
 *                 @OA\Property(property="total", type="integer")),
 *             @OA\Property(property="communityFeedback", type="integer"),
 *             @OA\Property(property="timerJobsMinIntervalMinutes", type="integer")
 *         )
 *     ),
 *     @OA\Response(response=401, description="Not signed in")
 * )
 */
$app->get('/header/badges', function (Request $request, Response $response): Response {
    $dateParam = $request->getQueryParams()['date'] ?? null;
    $date = is_string($dateParam) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateParam) ? new \DateTime($dateParam) : null;

    try {
        return SlimUtils::renderJSON($response, HeaderBadgeService::getBadges(AuthenticationManager::getCurrentUser(), $date));
    } catch (\Throwable $e) {
        return SlimUtils::renderErrorJSON($response, gettext('Failed to load header badges'), [], 500, $e, $request);
    }
})->add(ReadOnlySessionMiddleware::class);
