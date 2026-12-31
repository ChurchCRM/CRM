<?php

use ChurchCRM\dto\Cart;
use ChurchCRM\Service\PropertyService;
use ChurchCRM\Slim\Middleware\CSRFMiddleware;
use ChurchCRM\Slim\Middleware\Request\Auth\EditRecordsRoleAuthMiddleware;
use ChurchCRM\Slim\Middleware\Request\Auth\EmailRoleAuthMiddleware;
use ChurchCRM\Slim\SlimUtils;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Routing\RouteCollectorProxy;

/**
 * @OA\Get(
 *     path="/cart/emails",
 *     summary="Get email addresses for all people currently in the session cart",
 *     tags={"Cart"},
 *     security={{"ApiKeyAuth":{}}},
 *     @OA\Response(response=200, description="Email list for the current cart",
 *         @OA\JsonContent(
 *             @OA\Property(property="emails", type="array", @OA\Items(type="string"),
 *                 description="Unique cart member email addresses (does not include sToEmailAddress, which the composer adds from the setting)"),
 *             @OA\Property(property="recipients", type="array", description="The same people with ids, for POST /api/email/send",
 *                 @OA\Items(type="object",
 *                     @OA\Property(property="personId", type="integer"),
 *                     @OA\Property(property="familyId", type="integer", nullable=true),
 *                     @OA\Property(property="name", type="string"),
 *                     @OA\Property(property="email", type="string")))
 *         )
 *     ),
 *     @OA\Response(response=401, description="Unauthorized"),
 *     @OA\Response(response=403, description="Email permission required")
 * )
 */
$app->get('/cart/emails', function (Request $request, Response $response): Response {
    try {
        $recipients = Cart::getEmailRecipients();

        return SlimUtils::renderJSON($response, [
            'emails'     => array_column($recipients, 'email'),
            'recipients' => $recipients,
        ]);
    } catch (\Throwable $e) {
        return SlimUtils::renderErrorJSON($response, gettext('Failed to retrieve cart email addresses'), [], 500, $e, $request);
    }
})->add(EmailRoleAuthMiddleware::class);

$app->group('/cart', function (RouteCollectorProxy $group): void {
    /**
     * @OA\Get(
     *     path="/cart/",
     *     summary="Get the current session people cart contents",
     *     tags={"Cart"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Response(response=200, description="Array of person IDs currently in the cart",
     *         @OA\JsonContent(@OA\Property(property="PeopleCart", type="array", @OA\Items(type="integer")))
     *     )
     * )
     */
    $group->get('/', function (Request $request, Response $response, array $args): Response {
        return SlimUtils::renderJSON($response, ['PeopleCart' => Cart::getPersonIds()]);
    });

    /**
     * @OA\Post(
     *     path="/cart/",
     *     summary="Add persons, a family, or a group to the session cart",
     *     tags={"Cart"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\RequestBody(required=true,
     *         @OA\JsonContent(
     *             @OA\Property(property="Persons", type="array", @OA\Items(type="integer"), description="Array of person IDs to add"),
     *             @OA\Property(property="Family", type="integer", description="Family ID to add all members from"),
     *             @OA\Property(property="Group", type="integer", description="Group ID to add all members from")
     *         )
     *     ),
     *     @OA\Response(response=200, description="Persons, family, or group added to cart"),
     *     @OA\Response(response=400, description="Invalid or missing request data")
     * )
     */
    $group->post('/', function (Request $request, Response $response, array $args): Response {
        try {
            $cartPayload = $request->getParsedBody();
            $result = null;

            if (isset($cartPayload['Persons']) && is_array($cartPayload['Persons']) && count($cartPayload['Persons']) > 0) {
                // Validate all Person IDs are numeric
                foreach ($cartPayload['Persons'] as $personId) {
                    if (!is_numeric($personId)) {
                        $e = new \Exception('Invalid Person ID in array: ' . json_encode($personId));
                        return SlimUtils::renderErrorJSON($response, gettext('Invalid request data'), [], 400, $e, $request);
                    }
                }
                // Cast to integers for safety
                $validPersonIds = array_map(intval(...), $cartPayload['Persons']);
                $result = Cart::addPersonArray($validPersonIds);
            } elseif (isset($cartPayload['Family'])) {
                // Validate Family ID is numeric
                if (!is_numeric($cartPayload['Family'])) {
                    $e = new \Exception('Invalid Family ID: ' . json_encode($cartPayload['Family']));
                    return SlimUtils::renderErrorJSON($response, gettext('Invalid request data'), [], 400, $e, $request);
                }
                $result = Cart::addFamily((int)$cartPayload['Family']);
            } elseif (isset($cartPayload['Group'])) {
                // Validate Group ID is numeric
                if (!is_numeric($cartPayload['Group'])) {
                    $e = new \Exception('Invalid Group ID: ' . json_encode($cartPayload['Group']));
                    return SlimUtils::renderErrorJSON($response, gettext('Invalid request data'), [], 400, $e, $request);
                }
                Cart::addGroup((int)$cartPayload['Group']);
        } else {
            $e = new \Exception('Missing required field: Persons, Family, or Group');
            return SlimUtils::renderErrorJSON($response, gettext('Invalid request data'), [], 400, $e, $request);
        }

            // Return result with added/duplicate information if available
            if ($result !== null) {
                return SlimUtils::renderJSON($response, $result);
            }

            return SlimUtils::renderSuccessJSON($response);
        } catch (\Throwable $e) {
            return SlimUtils::renderErrorJSON($response, gettext('Invalid request data'), [], 400, $e, $request);
        }
    });

    /**
     * @OA\Post(
     *     path="/cart/emptyToGroup",
     *     summary="Move all persons in the cart into a group with a specified role",
     *     tags={"Cart"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\RequestBody(required=true,
     *         @OA\JsonContent(
     *             required={"groupID","groupRoleID"},
     *             @OA\Property(property="groupID", type="integer"),
     *             @OA\Property(property="groupRoleID", type="integer")
     *         )
     *     ),
     *     @OA\Response(response=200, description="Cart persons added to the group"),
     *     @OA\Response(response=400, description="Invalid or missing groupID/groupRoleID")
     * )
     */
    $group->post('/emptyToGroup', function (Request $request, Response $response, array $args): Response {
        try {
            $cartPayload = $request->getParsedBody();

            // Validate required fields exist
            if (!isset($cartPayload['groupID']) || !isset($cartPayload['groupRoleID'])) {
                $e = new \Exception('Missing required parameters: groupID=' . (isset($cartPayload['groupID']) ? 'set' : 'missing') . ', groupRoleID=' . (isset($cartPayload['groupRoleID']) ? 'set' : 'missing'));
                return SlimUtils::renderErrorJSON($response, gettext('Invalid request data'), [], 400, $e, $request);
            }

            // Validate groupID is numeric
            if (!is_numeric($cartPayload['groupID'])) {
                $e = new \Exception('Invalid groupID: ' . json_encode($cartPayload['groupID']));
                return SlimUtils::renderErrorJSON($response, gettext('Invalid request data'), [], 400, $e, $request);
            }

            // Validate groupRoleID is numeric
            if (!is_numeric($cartPayload['groupRoleID'])) {
                $e = new \Exception('Invalid groupRoleID: ' . json_encode($cartPayload['groupRoleID']));
                return SlimUtils::renderErrorJSON($response, gettext('Invalid request data'), [], 400, $e, $request);
            }

            $totalPeople = Cart::countPeople();

            $failedPeople = Cart::emptyToGroup(
                (int) $cartPayload['groupID'],
                (int) $cartPayload['groupRoleID']
            );

            $failedCount = count($failedPeople);
            $successCount = $totalPeople - $failedCount;

            if ($failedCount > 0) {
                return SlimUtils::renderJSON($response, [
                    'status' => 'partial_success',
                    'message' => sprintf(
                        gettext('%d people added successfully; %d people could not be added and remain in the cart.'),
                        $successCount,
                        $failedCount
                    ),
                    'successCount' => $successCount,
                    'failedCount' => $failedCount,
                    'failedPeople' => $failedPeople,
                ]);
            }

            return SlimUtils::renderJSON($response, [
                'status' => 'success',
                'message' => gettext('record(s) successfully added to selected Group.'),
                'successCount' => $successCount,
                'failedCount' => 0,
                'failedPeople' => [],
            ]);
        } catch (\Throwable $e) {
            return SlimUtils::renderErrorJSON($response, gettext('Invalid request data'), [], 400, $e, $request);
        }
    });

    /**
     * @OA\Post(
     *     path="/cart/removeGroup",
     *     summary="Remove all members of a group from the session cart",
     *     tags={"Cart"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\RequestBody(required=true,
     *         @OA\JsonContent(
     *             required={"Group"},
     *             @OA\Property(property="Group", type="integer", description="Group ID whose members should be removed from the cart")
     *         )
     *     ),
     *     @OA\Response(response=200, description="Group members removed from cart"),
     *     @OA\Response(response=400, description="Invalid or missing Group ID")
     * )
     */
    $group->post('/removeGroup', function (Request $request, Response $response, array $args): Response {
        try {
            $cartPayload = $request->getParsedBody();

            // Validate required field exists
            if (!isset($cartPayload['Group'])) {
                $e = new \Exception('Missing required parameter: Group');
                return SlimUtils::renderErrorJSON($response, gettext('Invalid request data'), [], 400, $e, $request);
            }

            // Validate Group is numeric
            if (!is_numeric($cartPayload['Group'])) {
                $e = new \Exception('Invalid Group ID: ' . json_encode($cartPayload['Group']));
                return SlimUtils::renderErrorJSON($response, gettext('Invalid request data'), [], 400, $e, $request);
            }

            Cart::removeGroup((int)$cartPayload['Group']);
            return SlimUtils::renderJSON($response, [
                'status' => 'success',
                'message' => gettext('record(s) successfully deleted from the selected Group.'),
            ]);
        } catch (\Throwable $e) {
            return SlimUtils::renderErrorJSON($response, gettext('Invalid request data'), [], 400, $e, $request);
        }
    });

    /**
     * @OA\Delete(
     *     path="/cart/",
     *     summary="Remove persons or a family from the cart, or empty the entire cart",
     *     tags={"Cart"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\RequestBody(
     *         @OA\JsonContent(
     *             @OA\Property(property="Persons", type="array", @OA\Items(type="integer"), description="Person IDs to remove"),
     *             @OA\Property(property="Family", type="integer", description="Family ID — removes all family members from cart"),
     *             description="Omit body to empty the entire cart"
     *         )
     *     ),
     *     @OA\Response(response=200, description="Cart updated",
     *         @OA\JsonContent(
     *             @OA\Property(property="status", type="string"),
     *             @OA\Property(property="message", type="string")
     *         )
     *     ),
     *     @OA\Response(response=400, description="Invalid request data")
     * )
     */
    /**
     * delete. This will empty the cart.
     */
    $group->delete('/', function (Request $request, Response $response, array $args): Response {
        try {
            $cartPayload = $request->getParsedBody();
            $sMessage = gettext('Your cart is empty');
            if (isset($cartPayload['Persons']) && is_array($cartPayload['Persons']) && count($cartPayload['Persons']) > 0) {
                // Validate all IDs are numeric
                foreach ($cartPayload['Persons'] as $personId) {
                    if (!is_numeric($personId)) {
                        $e = new \Exception('Invalid Person ID in array: ' . json_encode($personId));
                        return SlimUtils::renderErrorJSON($response, gettext('Invalid request data'), [], 400, $e, $request);
                    }
                }
                // Cast to integers for safety
                $validPersonIds = array_map(intval(...), $cartPayload['Persons']);
                Cart::removePersonArray($validPersonIds);
                $sMessage = gettext('Person(s) removed from cart');
            } elseif (isset($cartPayload['Family'])) {
                // Validate Family ID is numeric
                if (!is_numeric($cartPayload['Family'])) {
                    $e = new \Exception('Invalid Family ID: ' . json_encode($cartPayload['Family']));
                    return SlimUtils::renderErrorJSON($response, gettext('Invalid request data'), [], 400, $e, $request);
                }
                Cart::removeFamily((int)$cartPayload['Family']);
                $sMessage = gettext('Family removed from cart');
            } else {
                if (Cart::hasPeople()) {
                    Cart::emptyAll();
                    $sMessage = gettext('Your cart has been successfully emptied');
                }
            }

            return SlimUtils::renderJSON($response, [
                'status' => 'success',
                'message' => $sMessage,
            ]);
        } catch (\Throwable $e) {
            return SlimUtils::renderErrorJSON($response, gettext('Invalid request data'), [], 400, $e, $request);
        }
    });

    // Edit Records once for both property actions. The same permission assigns a property to one person.
    $group->group('', function (RouteCollectorProxy $properties): void {
        /**
         * @OA\Post(
         *     path="/cart/assign-property",
         *     summary="Assign a person property to every person in the session cart (EditRecords role required)",
         *     description="People who already have the property are skipped, and an existing value is left unchanged. A prompted property asks for one value and stores it for everyone newly assigned. Family and group properties are refused.",
         *     tags={"Cart"},
         *     security={{"ApiKeyAuth":{}}},
         *     @OA\RequestBody(required=true,
         *         @OA\JsonContent(
         *             required={"propertyId"},
         *             @OA\Property(property="propertyId", type="integer"),
         *             @OA\Property(property="value", type="string", description="Stored only when the property has a prompt. Empty stores N/A.")
         *         )
         *     ),
         *     @OA\Response(response=200, description="Assignment finished",
         *         @OA\JsonContent(
         *             @OA\Property(property="status", type="string", example="success"),
         *             @OA\Property(property="assigned", type="integer"),
         *             @OA\Property(property="alreadyHad", type="integer"),
         *             @OA\Property(property="message", type="string")
         *         )
         *     ),
         *     @OA\Response(response=400, description="Empty cart, invalid propertyId, or a property that is not a person property"),
         *     @OA\Response(response=401, description="Unauthorized"),
         *     @OA\Response(response=403, description="EditRecords role required")
         * )
         */
        $properties->post('/assign-property', function (Request $request, Response $response): Response {
            $parsed = cartPersonPropertyBody($request, true);
            if ($parsed === null) {
                $e = new \InvalidArgumentException('Invalid propertyId');

                return SlimUtils::renderErrorJSON($response, gettext('Invalid request data'), [], 400, $e, $request);
            }
            [$propertyId, $value] = $parsed;

            $personIds = Cart::getPersonIds();
            if ($personIds === []) {
                $e = new \InvalidArgumentException('Empty cart');

                return SlimUtils::renderErrorJSON($response, gettext('Your cart is empty'), [], 400, $e, $request);
            }

            try {
                $counts = PropertyService::assignToPeople($propertyId, $personIds, $value);

                return SlimUtils::renderJSON($response, [
                    'status' => 'success',
                    'assigned' => $counts['assigned'],
                    'alreadyHad' => $counts['alreadyHad'],
                    'message' => sprintf(
                        gettext('People updated: %1$d. Already had it: %2$d'),
                        $counts['assigned'],
                        $counts['alreadyHad']
                    ),
                ]);
            } catch (\InvalidArgumentException $e) {
                return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 400, $e, $request);
            } catch (\Throwable $e) {
                return SlimUtils::renderErrorJSON($response, gettext('The property could not be assigned.'), [], 500, $e, $request);
            }
        });

        /**
         * @OA\Post(
         *     path="/cart/remove-property",
         *     summary="Remove a person property from every person in the session cart (EditRecords role required)",
         *     tags={"Cart"},
         *     security={{"ApiKeyAuth":{}}},
         *     @OA\RequestBody(required=true,
         *         @OA\JsonContent(
         *             required={"propertyId"},
         *             @OA\Property(property="propertyId", type="integer")
         *         )
         *     ),
         *     @OA\Response(response=200, description="Removal finished",
         *         @OA\JsonContent(
         *             @OA\Property(property="status", type="string", example="success"),
         *             @OA\Property(property="removed", type="integer"),
         *             @OA\Property(property="didNotHave", type="integer"),
         *             @OA\Property(property="message", type="string")
         *         )
         *     ),
         *     @OA\Response(response=400, description="Empty cart, invalid propertyId, or a property that is not a person property"),
         *     @OA\Response(response=401, description="Unauthorized"),
         *     @OA\Response(response=403, description="EditRecords role required")
         * )
         */
        $properties->post('/remove-property', function (Request $request, Response $response): Response {
            $parsed = cartPersonPropertyBody($request, false);
            if ($parsed === null) {
                $e = new \InvalidArgumentException('Invalid propertyId');

                return SlimUtils::renderErrorJSON($response, gettext('Invalid request data'), [], 400, $e, $request);
            }
            [$propertyId] = $parsed;

            $personIds = Cart::getPersonIds();
            if ($personIds === []) {
                $e = new \InvalidArgumentException('Empty cart');

                return SlimUtils::renderErrorJSON($response, gettext('Your cart is empty'), [], 400, $e, $request);
            }

            try {
                $counts = PropertyService::removeFromPeople($propertyId, $personIds);

                return SlimUtils::renderJSON($response, [
                    'status' => 'success',
                    'removed' => $counts['removed'],
                    'didNotHave' => $counts['didNotHave'],
                    'message' => sprintf(
                        gettext('People updated: %1$d. Did not have it: %2$d'),
                        $counts['removed'],
                        $counts['didNotHave']
                    ),
                ]);
            } catch (\InvalidArgumentException $e) {
                return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 400, $e, $request);
            } catch (\Throwable $e) {
                return SlimUtils::renderErrorJSON($response, gettext('The property could not be unassigned.'), [], 500, $e, $request);
            }
        });
    })->add(new CSRFMiddleware())->add(EditRecordsRoleAuthMiddleware::class);
});

/**
 * @return array{0: int, 1: string}|null null when propertyId is missing or not a positive number
 */
function cartPersonPropertyBody(Request $request, bool $withValue): ?array
{
    $payload = $request->getParsedBody();
    if (!is_array($payload) || !isset($payload['propertyId']) || !is_numeric($payload['propertyId']) || (int) $payload['propertyId'] <= 0) {
        return null;
    }

    $value = '';
    if ($withValue && isset($payload['value']) && is_scalar($payload['value'])) {
        $value = (string) $payload['value'];
    }

    return [(int) $payload['propertyId'], $value];
}
