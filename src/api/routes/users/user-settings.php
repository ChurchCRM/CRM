<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\model\ChurchCRM\UserSetting;
use ChurchCRM\Service\FirstWalkService;
use ChurchCRM\Service\UserService;
use ChurchCRM\Service\OwnerService;
use ChurchCRM\Slim\Middleware\Api\UserMiddleware;
use ChurchCRM\Slim\SlimUtils;
use ChurchCRM\Utils\DateTimeUtils;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Routing\RouteCollectorProxy;

$app->group('/user/{userId:[0-9]+}/setting', function (RouteCollectorProxy $group): void {
    /**
     * @OA\Get(
     *     path="/user/{userId}/setting/{settingName}",
     *     summary="Get a named setting value for a user",
     *     tags={"Users"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="userId", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="settingName", in="path", required=true, @OA\Schema(type="string")),
     *     @OA\Response(response=200, description="Setting value",
     *         @OA\JsonContent(@OA\Property(property="value", type="string"))
     *     )
     * )
     */
    $group->get('/{settingName}', function (Request $request, Response $response, array $args): Response {
        $user = $request->getAttribute('user');
        $settingName = $args['settingName'];
        $setting = $user->getSetting($settingName);
        $value = '';
        if ($setting) {
            $value = $setting->getValue();
        }

        return SlimUtils::renderJSON($response, ['value' => $value]);
    });

    /**
     * @OA\Post(
     *     path="/user/{userId}/setting/{settingName}",
     *     summary="Set a named setting value for a user",
     *     tags={"Users"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="userId", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="settingName", in="path", required=true, @OA\Schema(type="string")),
     *     @OA\RequestBody(required=true,
     *         @OA\JsonContent(@OA\Property(property="value", type="string"))
     *     ),
     *     @OA\Response(response=200, description="Updated setting value",
     *         @OA\JsonContent(@OA\Property(property="value", type="string"))
     *     )
     * )
     */
    $group->post('/{settingName}', function (Request $request, Response $response, array $args): Response {
        $user = $request->getAttribute('user');
        $ownerReason = OwnerService::protectedReason($user, AuthenticationManager::getCurrentUser());
        if ($ownerReason !== null) {
            return SlimUtils::renderErrorJSON($response, $ownerReason, [], 403);
        }
        $settingName = $args['settingName'];

        $value = ((array) $request->getParsedBody())['value'] ?? null;
        $classColumn = '(' . implode('|', UserSetting::SUNDAYSCHOOL_CLASS_COLUMNS) . ')';
        $formats = [
            UserSetting::UI_LOCALE => '/^([a-z]{2,3}(_[A-Za-z0-9]{2,8})*)?$/',
            'ui.table.size' => '/^-?\d{1,4}$/',
            'ui.sidebar.folded' => '/^[01]$/',
            FirstWalkService::SETTING => FirstWalkService::VALUE_PATTERN,
            'ui.landing' => '/^(people|groups|sundayschool|events|finance|deposits|admin)$/',
            'ui.dashboard.people.days' => '/^(7|14|30|60|90|180)$/',
            'ui.dashboard.finance.range' => '/^(days:(30|90|365)|fy|all)$/',
            'ui.calendar.view' => '/^(dayGridMonth|timeGridWeek|timeGridDay|listMonth)$/',
            'ui.calendar.theme' => '/^(forma|classic|breezy|monarch|pulse)$/',
            'ui.calendar.printView' => '/^(current|dayGridMonth|timeGridWeek|listMonth)$/',
            'ui.calendar.printStyle' => '/^(standard|compact)$/',
            UserSetting::SUNDAYSCHOOL_CLASS_HIDDEN_COLUMNS => '/^(' . $classColumn . '(,' . $classColumn . ')*)?$/',
        ];
        $attendanceDates = [
            UserSetting::SUNDAYSCHOOL_ATTENDANCE_FIRST_SUNDAY => true,
            UserSetting::SUNDAYSCHOOL_ATTENDANCE_LAST_SUNDAY => true,
        ];
        for ($i = 1; $i <= 8; $i++) {
            $attendanceDates[UserSetting::SUNDAYSCHOOL_ATTENDANCE_NO_SCHOOL . $i] = true;
        }
        // The database treats differently cased setting names as the same key.
        $isAttendanceDate = isset(array_change_key_case($attendanceDates)[strtolower($settingName)]);
        $validDate = is_string($value) && ($value === '' || (strlen($value) === 10
            && DateTimeUtils::parseIsoDate($value, UserSetting::SUNDAYSCHOOL_ATTENDANCE_MIN_YEAR) !== ''));
        if (
            !preg_match('/^[A-Za-z0-9_.-]{1,50}$/', $settingName)
            || !is_scalar($value)
            || strlen((string) $value) > 50
            || (isset($formats[$settingName]) && !preg_match($formats[$settingName], (string) $value) && !(str_starts_with($settingName, 'ui.calendar.') && (string) $value === ''))
            || ($isAttendanceDate && (!isset($attendanceDates[$settingName]) || !$validDate))
        ) {
            return SlimUtils::renderErrorJSON($response, gettext('Invalid setting name or value'), [], 400);
        }
        $value = (string) $value;
        if (isset($formats[$settingName]) && str_starts_with($settingName, 'ui.calendar.') && $value === '') {
            $user->clearSetting($settingName);

            return SlimUtils::renderJSON($response, ['value' => '']);
        }
        if ($settingName === UserSetting::UI_LOCALE) {
            UserService::saveLocale($user->getId(), $value);
        } else {
            $user->setSetting($settingName, $value);
        }

        return SlimUtils::renderJSON($response, ['value' => $value]);
    });
})->add(UserMiddleware::class);
