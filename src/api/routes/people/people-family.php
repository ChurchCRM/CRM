<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\ChurchMetaData;
use ChurchCRM\dto\Photo;
use ChurchCRM\Exceptions\PhotoSizeException;
use ChurchCRM\Exceptions\PersonDeletionBlockedException;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\model\ChurchCRM\FamilyCustomQuery;
use ChurchCRM\model\ChurchCRM\NoteQuery;
use ChurchCRM\model\ChurchCRM\PledgeQuery;
use ChurchCRM\Utils\LoggerUtils;
use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\Map\FamilyTableMap;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\Service\FamilyStatusService;
use ChurchCRM\Service\FinanceAuditService;
use ChurchCRM\Service\FamilyPortalInvitationService;
use ChurchCRM\Service\FamilyRelationshipService;
use ChurchCRM\Service\FamilyService;
use ChurchCRM\Service\PersonDeletionService;
use ChurchCRM\Service\GivingAttributionService;
use ChurchCRM\Service\PropertyService;
use ChurchCRM\Service\SystemService;
use ChurchCRM\Slim\Middleware\Request\Auth\DeleteRecordRoleAuthMiddleware;
use ChurchCRM\Slim\Middleware\Request\Auth\EditRecordsRoleAuthMiddleware;
use ChurchCRM\Slim\Middleware\Api\FamilyMiddleware;
use ChurchCRM\Slim\Middleware\Api\FamilyReadMiddleware;
use ChurchCRM\Slim\SlimUtils;
use ChurchCRM\Utils\GeoUtils;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Propel;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpNotFoundException;
use Slim\Routing\RouteCollectorProxy;
use Slim\HttpCache\Cache;

$app->group('/family/{familyId:[0-9]+}', function (RouteCollectorProxy $group): void {
    /**
     * @OA\Get(
     *     path="/family/{familyId}/photo",
     *     summary="Get uploaded photo for a family (binary image)",
     *     tags={"Families"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="familyId", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Binary image data"),
     *     @OA\Response(response=404, description="No uploaded photo exists for this family or family not found")
     * )
     */
    // Returns uploaded photo only - 404 if no uploaded photo
    $group->get('/photo', function (Request $request, Response $response, array $args): Response {
        /** @var \ChurchCRM\model\ChurchCRM\Family $family */
        $family = $request->getAttribute('family');

        $photo = new Photo('Family', $family->getId());

        if (!$photo->hasUploadedPhoto()) {
            throw new HttpNotFoundException($request, 'No uploaded photo exists for this family');
        }

        return SlimUtils::renderPhoto($response, $photo);
    })->add(new Cache('private', Photo::CACHE_DURATION_SECONDS));

    /**
     * @OA\Get(
     *     path="/family/{familyId}/avatar",
     *     summary="Get avatar info JSON for a family (for client-side rendering)",
     *     tags={"Families"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="familyId", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Avatar info object (type, url, initials, color, etc.)"),
     *     @OA\Response(response=404, description="Family not found")
     * )
     */
    // Returns avatar info JSON for client-side rendering.
    // No cache middleware - needs to reflect immediate photo upload changes.
    $group->get('/avatar', function (Request $request, Response $response, array $args): Response {
        /** @var \ChurchCRM\model\ChurchCRM\Family $family */
        $family = $request->getAttribute('family');

        $avatarInfo = Photo::getAvatarInfo('Family', $family->getId());
        return SlimUtils::renderJSON($response, $avatarInfo);
    });

    /**
     * @OA\Get(
     *     path="/family/{familyId}/nav",
     *     summary="Get previous and next family IDs for navigation",
     *     tags={"Families"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="familyId", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Navigation IDs",
     *         @OA\JsonContent(
     *             @OA\Property(property="PreFamilyId", type="integer"),
     *             @OA\Property(property="NextFamilyId", type="integer")
     *         )
     *     )
     * )
     */
    $group->get('/nav', function (Request $request, Response $response, array $args): Response {
        /** @var Family $family */
        $family = $request->getAttribute('family');

        $familyNav = [];
        $familyNav['PreFamilyId'] = 0;
        $familyNav['NextFamilyId'] = 0;

        $tempFamily = FamilyQuery::create()
            ->filterById($family->getId(), Criteria::LESS_THAN)
            ->orderById(Criteria::DESC)->findOne();
        if ($tempFamily) {
            $familyNav['PreFamilyId'] = $tempFamily->getId();
        }

        $tempFamily = FamilyQuery::create()
            ->filterById($family->getId(), Criteria::GREATER_THAN)
            ->orderById()
            ->findOne();
        if ($tempFamily) {
            $familyNav['NextFamilyId'] = $tempFamily->getId();
        }

        return SlimUtils::renderJSON($response, $familyNav);
    });

    /**
     * @OA\Get(
     *     path="/family/{familyId}/relationships",
     *     summary="List the families related to this family",
     *     tags={"Families"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="familyId", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Related families sorted by name. `type` names the related family as seen from this family (`parent`, `child`, `sibling`, `extended`, `previous_household`, `new_household`, `other`).",
     *         @OA\JsonContent(@OA\Property(property="relationships", type="array", @OA\Items(
     *             @OA\Property(property="id", type="integer", description="Relationship ID"),
     *             @OA\Property(property="familyId", type="integer"),
     *             @OA\Property(property="familyName", type="string"),
     *             @OA\Property(property="type", type="string"),
     *             @OA\Property(property="typeLabel", type="string"),
     *             @OA\Property(property="active", type="boolean"),
     *             @OA\Property(property="uri", type="string"),
     *             @OA\Property(property="nextOfKin", type="boolean", description="True when this family has marked the related family as next of kin")
     *         )))
     *     ),
     *     @OA\Response(response=403, description="Access denied"),
     *     @OA\Response(response=404, description="Family not found")
     * )
     */
    $group->get('/relationships', function (Request $request, Response $response, array $args): Response {
        /** @var Family $family */
        $family = $request->getAttribute('family');

        return SlimUtils::renderJSON($response, [
            'relationships' => (new FamilyRelationshipService())->getRelatedFamilies((int) $family->getId()),
        ]);
    });
})->add(FamilyReadMiddleware::class);

$app->group('/family/{familyId:[0-9]+}', function (RouteCollectorProxy $group): void {
    /**
     * @OA\Post(
     *     path="/family/{familyId}/photo",
     *     summary="Upload a family photo from base64 data (EditRecords role required)",
     *     tags={"Families"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="familyId", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\RequestBody(required=true,
     *         @OA\JsonContent(@OA\Property(property="imgBase64", type="string", description="Base64-encoded image data"))
     *     ),
     *     @OA\Response(response=200, description="Photo uploaded successfully",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean"),
     *             @OA\Property(property="hasPhoto", type="boolean")
     *         )
     *     ),
     *     @OA\Response(response=400, description="Failed to upload photo"),
     *     @OA\Response(response=403, description="EditRecords role required"),
     *     @OA\Response(response=413, description="PHP discarded the request body because it exceeded the server upload limit")
     * )
     */
    $group->post('/photo', function (Request $request, Response $response): Response {
        /** @var Family $family */
        $family = $request->getAttribute('family');
        $input = $request->getParsedBody();

        if (empty($input) || !isset($input['imgBase64'])) {
            // 413 only when PHP genuinely threw the body away for size; a body
            // that arrived without imgBase64 is a malformed request whatever its
            // Content-Length claims (issue #9771).
            if (SlimUtils::isBodyDiscardedForSize($request)) {
                return SlimUtils::renderErrorJSON(
                    $response,
                    sprintf(gettext('File size exceeds the server limit of %s'), SystemService::getMaxUploadFileSize(true)),
                    [],
                    413
                );
            }
            return SlimUtils::renderErrorJSON($response, gettext('Missing image data in request'), [], 400);
        }

        try {
            $family->setImageFromBase64($input['imgBase64']);
            // Refresh photo status and return updated info
            $family->getPhoto()->refresh();
            return SlimUtils::renderJSON($response, [
                'success' => true,
                'hasPhoto' => $family->getPhoto()->hasUploadedPhoto()
            ]);
        } catch (PhotoSizeException $e) {
            return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 413, $e, $request);
        } catch (\Throwable $e) {
            return SlimUtils::renderErrorJSON($response, gettext('Failed to upload family photo'), [], 400, $e, $request);
        }
    })->add(EditRecordsRoleAuthMiddleware::class);

    /**
     * @OA\Delete(
     *     path="/family/{familyId}/photo",
     *     summary="Delete a family's uploaded photo (EditRecords role required)",
     *     tags={"Families"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="familyId", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Photo deletion result",
     *         @OA\JsonContent(@OA\Property(property="success", type="boolean"))
     *     ),
     *     @OA\Response(response=403, description="EditRecords role required")
     * )
     */
    $group->delete('/photo', function (Request $request, Response $response, array $args): Response {
        /** @var Family $family */
        $family = $request->getAttribute('family');

        return SlimUtils::renderJSON($response, ['success' => $family->deletePhoto()]);
    })->add(EditRecordsRoleAuthMiddleware::class);

    /**
     * @OA\Post(
     *     path="/family/{familyId}/relationships",
     *     summary="Link another family to this family (EditRecords role required)",
     *     tags={"Families"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="familyId", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\RequestBody(required=true,
     *         @OA\JsonContent(
     *             required={"relatedFamilyId", "type"},
     *             @OA\Property(property="relatedFamilyId", type="integer"),
     *             @OA\Property(property="type", type="string", enum={"parent", "child", "sibling", "extended", "previous_household", "new_household", "other"}, description="The related family as seen from this family"),
     *             @OA\Property(property="nextOfKin", type="boolean", description="Mark the related family as next of kin for this family. Omitted means false.")
     *         )
     *     ),
     *     @OA\Response(response=201, description="Link created",
     *         @OA\JsonContent(@OA\Property(property="id", type="integer", description="Relationship ID"))
     *     ),
     *     @OA\Response(response=400, description="Unknown type, or the family linked to itself"),
     *     @OA\Response(response=403, description="EditRecords role required"),
     *     @OA\Response(response=404, description="Family or related family not found"),
     *     @OA\Response(response=409, description="The two families are already related")
     * )
     */
    $group->post('/relationships', function (Request $request, Response $response): Response {
        /** @var Family $family */
        $family = $request->getAttribute('family');
        $body = (array) $request->getParsedBody();
        $nextOfKin = false;
        if (array_key_exists('nextOfKin', $body)) {
            $nextOfKin = FamilyRelationshipService::flagValue($body['nextOfKin']);
            if ($nextOfKin === null) {
                return SlimUtils::renderErrorJSON($response, gettext('Next of kin must be true or false'), [], 400);
            }
        }

        try {
            $relationship = (new FamilyRelationshipService())->link(
                $family,
                (int) ($body['relatedFamilyId'] ?? 0),
                (string) ($body['type'] ?? ''),
                $nextOfKin
            );
        } catch (\InvalidArgumentException $e) {
            return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 400);
        } catch (\OutOfBoundsException $e) {
            return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 404);
        } catch (\DomainException $e) {
            return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 409);
        }

        return SlimUtils::renderJSON($response, ['id' => (int) $relationship->getId()], 201);
    })->add(EditRecordsRoleAuthMiddleware::class);

    /**
     * @OA\Delete(
     *     path="/family/{familyId}/relationships/{relationshipId}",
     *     summary="Remove a link between this family and another (EditRecords role required)",
     *     tags={"Families"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="familyId", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="relationshipId", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=204, description="Link removed"),
     *     @OA\Response(response=403, description="EditRecords role required"),
     *     @OA\Response(response=404, description="Family not found, or no such link on this family")
     * )
     */
    $group->delete('/relationships/{relationshipId:[0-9]+}', function (Request $request, Response $response, array $args): Response {
        /** @var Family $family */
        $family = $request->getAttribute('family');

        if (!(new FamilyRelationshipService())->unlink((int) $family->getId(), (int) $args['relationshipId'])) {
            throw new HttpNotFoundException($request, gettext('Relationship not found'));
        }

        return $response->withStatus(204);
    })->add(EditRecordsRoleAuthMiddleware::class);

    /**
     * @OA\Patch(
     *     path="/family/{familyId}/relationships/{relationshipId}",
     *     summary="Mark or clear this family's next of kin on an existing link (EditRecords role required)",
     *     tags={"Families"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="familyId", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="relationshipId", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\RequestBody(required=true,
     *         @OA\JsonContent(
     *             required={"nextOfKin"},
     *             @OA\Property(property="nextOfKin", type="boolean", description="True marks the other family as next of kin for this family only")
     *         )
     *     ),
     *     @OA\Response(response=200, description="Next of kin updated",
     *         @OA\JsonContent(@OA\Property(property="nextOfKin", type="boolean"))
     *     ),
     *     @OA\Response(response=400, description="nextOfKin was missing or not a boolean"),
     *     @OA\Response(response=403, description="EditRecords role required"),
     *     @OA\Response(response=404, description="Family not found, or no such link on this family")
     * )
     */
    $group->patch('/relationships/{relationshipId:[0-9]+}', function (Request $request, Response $response, array $args): Response {
        /** @var Family $family */
        $family = $request->getAttribute('family');
        $body = (array) $request->getParsedBody();
        if (!array_key_exists('nextOfKin', $body)) {
            return SlimUtils::renderErrorJSON($response, gettext('Next of kin must be true or false'), [], 400);
        }
        $nextOfKin = FamilyRelationshipService::flagValue($body['nextOfKin']);
        if ($nextOfKin === null) {
            return SlimUtils::renderErrorJSON($response, gettext('Next of kin must be true or false'), [], 400);
        }

        if (!(new FamilyRelationshipService())->setNextOfKin((int) $family->getId(), (int) $args['relationshipId'], $nextOfKin)) {
            throw new HttpNotFoundException($request, gettext('Relationship not found'));
        }

        return SlimUtils::renderJSON($response, ['nextOfKin' => $nextOfKin]);
    })->add(EditRecordsRoleAuthMiddleware::class);

    /**
     * @OA\Get(
     *     path="/family/{familyId}",
     *     operationId="getFamily",
     *     summary="Get a family object by ID",
     *     tags={"Families"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="familyId", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Family object. `Address` is the primary/physical address.
     *         The optional second address (#9743) is exposed additively as `SecondAddress1`, `SecondAddress2`,
     *         `SecondCity`, `SecondState`, `SecondZip`, `SecondCountry` and `SecondIsMailing`, alongside the
     *         resolved `MailingAddress` object (the flagged second address when set, the primary otherwise).",
     *         @OA\JsonContent(ref="#/components/schemas/Family")
     *     ),
     *     @OA\Response(response=403, description="Access denied"),
     *     @OA\Response(response=404, description="Family not found")
     * )
     */
    $group->get('', function (Request $request, Response $response, array $args): Response {
        /** @var Family $family */
        $family = $request->getAttribute('family');

        return SlimUtils::renderJSON($response, $family->toArray());
    });

    /**
     * @OA\Get(
     *     path="/family/{familyId}/geolocation",
     *     summary="Get geolocation and straight-line distance from church for a family",
     *     description="distance is straight-line, in the sDistanceUnit unit, and null when either location is unknown. duration is always null.",
     *     tags={"Families"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="familyId", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Latitude, longitude, distance and duration"),
     *     @OA\Response(response=403, description="Access denied")
     * )
     */
    $group->get('/geolocation', function (Request $request, Response $response, array $args): Response {
        /** @var Family $family */
        $family = $request->getAttribute('family');

        if (!AuthenticationManager::getCurrentUser()->canReadFamily((int) $family->getId())) {
            return SlimUtils::renderErrorJSON($response, gettext('Access Denied'), [], 403);
        }

        $lat = (float) $family->getLatitude();
        $lng = (float) $family->getLongitude();
        $familyAddress = $family->getAddress();
        if (!$family->hasLatitudeAndLongitude() && $familyAddress !== '') {
            $coordinates = GeoUtils::getLatLong($familyAddress, null, null, null, $family->getCountry());
            $lat = $coordinates['Latitude'];
            $lng = $coordinates['Longitude'];
        }

        $churchLat = (float) SystemConfig::getValue('iChurchLatitude');
        $churchLng = (float) SystemConfig::getValue('iChurchLongitude');
        if ($lat && $lng && !ChurchMetaData::hasChurchLocation()) {
            $coordinates = GeoUtils::getLatLong(ChurchMetaData::getChurchFullAddress(), null, null, null, ChurchMetaData::getChurchCountry());
            $churchLat = $coordinates['Latitude'];
            $churchLng = $coordinates['Longitude'];
        }
        $known = $lat && $lng && ($churchLat || $churchLng);

        return SlimUtils::renderJSON($response, [
            'Latitude' => $lat,
            'Longitude' => $lng,
            'distance' => $known ? GeoUtils::latLonDistance($churchLat, $churchLng, $lat, $lng) : null,
            'duration' => null,
        ]);
    });

    /**
     * @OA\Post(
     *     path="/family/{familyId}/verify",
     *     summary="Send a verification email to the family",
     *     tags={"Families"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="familyId", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Verification email sent successfully"),
     *     @OA\Response(response=500, description="Error sending email")
     * )
     */
    $group->post('/verify', function (Request $request, Response $response, array $args): Response {
        /** @var Family $family */
        $family = $request->getAttribute('family');

        if (!SystemConfig::isEmailEnabled()) {
            return SlimUtils::renderErrorJSON(
                $response,
                gettext('Email is not configured. Please configure SMTP settings in System Settings.'),
                [],
                400
            );
        }

        try {
            $family->sendVerifyEmail();

            return SlimUtils::renderSuccessJSON($response);
        } catch (\Throwable $e) {
            return SlimUtils::renderErrorJSON($response, gettext('Error sending email(s)') , [], 500, $e, $request);
        }
    })->add(EditRecordsRoleAuthMiddleware::class);

    /**
     * @OA\Post(
     *     path="/family/{familyId}/verify/now",
     *     summary="Mark a family as verified immediately",
     *     tags={"Families"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="familyId", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Family marked as verified")
     * )
     */
    $group->post('/verify/now', function (Request $request, Response $response, array $args): Response {
        /** @var Family $family */
        $family = $request->getAttribute('family');
        $family->verify();

        return SlimUtils::renderSuccessJSON($response);
    })->add(EditRecordsRoleAuthMiddleware::class);

    /**
     * @OA\Post(
     *     path="/family/{familyId}/activate/{status}",
     *     summary="Activate or deactivate a family",
     *     description="Pass status=true to activate or status=false to deactivate the family. Its people follow: deactivating deactivates each active member (never the caller or the only administrator who can sign in), activating reactivates each living deactivated member. People with a staff account or portal permissions change only when the caller is an administrator.",
     *     tags={"Families"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="familyId", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="status", in="path", required=true, @OA\Schema(type="string", enum={"true","false"})),
     *     @OA\Response(response=200, description="Family activation status updated",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean"),
     *             @OA\Property(property="message", type="string", nullable=true, description="What changed for the family's people, to show the user; null when nobody else changed")
     *         )
     *     ),
     *     @OA\Response(response=400, description="Invalid status value")
     * )
     */
    /**
     * Update the family status to activated or deactivated with :familyId and :status true/false.
     * Pass true to activate and false to deactivate.
     */
    $group->post('/activate/{status}', function (Request $request, Response $response, array $args): Response {
        /** @var Family $family */
        $family = $request->getAttribute('family');

        // Normalize incoming status to boolean for clarity (true = activate, false = deactivate)
        $newStatus = filter_var($args['status'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($newStatus === null) {
            return SlimUtils::renderErrorJSON($response, gettext('Invalid status'), [], 400);
        }

        $message = (new FamilyStatusService())->setFamilyActive($family, $newStatus, AuthenticationManager::getCurrentUser());

        return SlimUtils::renderJSON($response, ['success' => true, 'message' => $message]);
    })->add(EditRecordsRoleAuthMiddleware::class);

    /**
     * @OA\Post(
     *     path="/family/{familyId}/approve-review",
     *     summary="Approve a self-registered family, clearing its needs-review flag and its members' flags",
     *     tags={"Families"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="familyId", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Family and its members approved",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean"),
     *             @OA\Property(property="invited", type="boolean", description="Whether the member portal invitation was emailed"),
     *             @OA\Property(property="cannotSignIn", type="object",
     *                 description="Present when no member of the family may sign in to the member portal, so nobody was invited",
     *                 @OA\Property(property="message", type="string"),
     *                 @OA\Property(property="members", type="array", @OA\Items(type="object",
     *                     @OA\Property(property="name", type="string"),
     *                     @OA\Property(property="reason", type="string")
     *                 ))
     *             )
     *         )
     *     )
     * )
     */
    $group->post('/approve-review', function (Request $request, Response $response, array $args): Response {
        /** @var Family $family */
        $family = $request->getAttribute('family');

        if ($family->getEnteredBy() !== Person::SELF_REGISTER || !$family->getNeedsReview()) {
            return SlimUtils::renderErrorJSON(
                $response,
                gettext('This family is not a pending self-registration'),
                [],
                400
            );
        }

        $con = Propel::getWriteConnection(FamilyTableMap::DATABASE_NAME);
        $con->beginTransaction();
        try {
            $family->setNeedsReview(false);
            $family->save($con);
            PersonQuery::create()
                ->filterByFamId($family->getId())
                ->update(['NeedsReview' => false], $con);
            $con->commit();
        } catch (\Throwable $e) {
            $con->rollBack();

            return SlimUtils::renderErrorJSON(
                $response,
                gettext('Could not approve this family'),
                [],
                500,
                $e,
                $request
            );
        }

        $invitations = new FamilyPortalInvitationService();
        $recipients = $invitations->recipientsFor($family);
        if ($recipients['emails'] === []) {
            return SlimUtils::renderJSON($response, [
                'success' => true,
                'invited' => false,
                'cannotSignIn' => [
                    'message' => $invitations->nobodyCanSignInMessage($family, $recipients),
                    'members' => $recipients['cannotSignIn'],
                ],
            ]);
        }

        // A failed email never undoes the approval.
        $invited = false;
        if (SystemConfig::isEmailEnabled()) {
            try {
                $invited = $family->sendVerifyEmail();
            } catch (\Throwable $e) {
                LoggerUtils::getAppLogger()->warning('Family approved but the portal invitation was not sent', ['familyId' => $family->getId(), 'exception' => $e]);
            }
        }

        return SlimUtils::renderJSON($response, ['success' => true, 'invited' => $invited]);
    })->add(EditRecordsRoleAuthMiddleware::class);

    /**
     * @OA\Post(
     *     path="/family/{familyId}/geocode",
     *     summary="Refresh geocoding (latitude/longitude) for a family's address",
     *     tags={"Families"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="familyId", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Geocoding result with lat/lng",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean"),
     *             @OA\Property(property="message", type="string"),
     *             @OA\Property(property="latitude", type="number", format="float"),
     *             @OA\Property(property="longitude", type="number", format="float")
     *         )
     *     ),
     *     @OA\Response(response=400, description="Family has no street address to geocode")
     * )
     */
    $group->post('/geocode', function (Request $request, Response $response, array $args): Response {
        $family = $request->getAttribute('family');

        if (empty(trim($family->getAddress1() ?? ''))) {
            return SlimUtils::renderErrorJSON(
                $response,
                gettext('Family has no street address to geocode'),
                [],
                400
            );
        }

        $familyService = new FamilyService();
        $success = $familyService->autoGeocodeFamily($family);

        $result = [
            'success' => $success,
            'message' => $success ? gettext('Geocoding successful') : gettext('Geocoding failed'),
            'latitude' => $family->getLatitude(),
            'longitude' => $family->getLongitude(),
        ];

        return SlimUtils::renderJSON($response, $result, $success ? 200 : 400);
    })->add(EditRecordsRoleAuthMiddleware::class);

    /**
     * @OA\Delete(
     *     path="/family/{familyId}",
     *     summary="Delete a family record and optionally its members (DeleteRecord role required)",
     *     tags={"Families"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="familyId", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="deleteMembers", in="query", required=false, @OA\Schema(type="boolean", default=false),
     *         description="If true, also delete all family members. If false, members are unlinked from the family."),
     *     @OA\Response(response=200, description="Family deleted"),
     *     @OA\Response(response=403, description="DeleteRecord role required, family has donations, or a member has protected history or a login the current user may not delete"),
     *     @OA\Response(response=404, description="Family not found")
     * )
     */
    $group->delete('', function (Request $request, Response $response, array $args): Response {
        /** @var Family $family */
        $family = $request->getAttribute('family');
        $familyId = $family->getId();
        $deleteMembers = filter_var($request->getQueryParams()['deleteMembers'] ?? 'false', FILTER_VALIDATE_BOOLEAN);

        $con = Propel::getWriteConnection(FamilyTableMap::DATABASE_NAME);
        $familyPhoto = $family->getPhoto();
        $memberPhotos = [];
        $memberIds = $deleteMembers ? array_map(intval(...), PersonQuery::create()->filterByFamId($familyId)->select(['Id'])->find($con)->toArray()) : [];
        try {
            $con->transaction(function () use ($family, $familyId, $deleteMembers, $memberIds, $con, &$memberPhotos): void {
                // Acquire the same lock as family-note writers before the first
                // consistent read in this transaction.
                PersonDeletionService::lockFamily((int) $familyId, $con);
                // Lock target members before the first nonlocking history read.
                // This serializes concurrent person-note writers even when
                // their notes have no family and take no family-row lock. The
                // acting person is locked in the same ascending order: the
                // deletion guard records released giving in finance history.
                if ($deleteMembers) {
                    $members = PersonDeletionService::lockFamilyMembers((int) $familyId, $memberIds, [FinanceAuditService::currentActorId()], $con);
                } else {
                    $members = PersonQuery::create()
                        ->filterByFamId($familyId)
                        ->orderById()
                        ->lockForUpdate()
                        ->find($con);
                }
                PersonDeletionService::assertFamilyNotesCanBeDeleted((int) $familyId, $con);

                // Never delete a family that has pledges or payments — it would orphan or distort church finance records.
                $financeCount = PledgeQuery::create()
                    ->filterByFamId($familyId)
                    ->count($con);
                if ($financeCount > 0) {
                    throw new PersonDeletionBlockedException(
                        gettext('Cannot delete a family that has pledges or payments. Set the family inactive instead to preserve financial history. Move the finance records only if appropriate.')
                    );
                }

                if ($deleteMembers) {
                    foreach ($members as $member) {
                        PersonDeletionService::assertCanDelete($member, $con);
                    }
                }

                // Delete associated notes
                NoteQuery::create()
                    ->filterByFamId($familyId)
                    ->delete($con);

                PropertyService::deleteAssignments(PropertyService::CLASS_FAMILY, $familyId, $con);

                if ($deleteMembers) {
                    foreach ($members as $member) {
                        $memberPhotos[] = $member->getPhoto();
                    }
                    $members->delete($con);
                } else {
                    // Unlink members from the family
                    $unlinkedIds = [];
                    foreach ($members as $member) {
                        $unlinkedIds[] = (int) $member->getId();
                        $member->setFamId(null);
                        $member->save($con);
                    }
                    if ($unlinkedIds !== []) {
                        PersonQuery::create()->filterById($unlinkedIds)->update(['IsGuardian' => false], $con);
                    }
                }

                // Remove custom field data via ORM
                FamilyCustomQuery::create()
                    ->filterByFamId($familyId)
                    ->delete($con);

                // Delete the family record itself. Family::preDelete() removes the
                // photo file from disk; member deletion above triggers Person::preDelete
                // for each member, which cleans up their photos too (#1697).
                // FAMILY_DELETED is dispatched from Family::postDelete(). See #9768.
                $family->delete($con);
            });
        } catch (PersonDeletionBlockedException $exception) {
            // A family cascade may be blocked by an individual member.
            // Recommend the family-level alternative as well as that member's reason.
            $message = $exception->getMessage();
            if (!str_contains($message, gettext('Set the family inactive instead'))) {
                $message .= ' ' . gettext('Set the family inactive instead of deleting it.');
            }
            return SlimUtils::renderErrorJSON($response, $message, [], 403, $exception, $request);
        } catch (\UnexpectedValueException $exception) {
            return SlimUtils::renderErrorJSON($response, $exception->getMessage(), [], 409);
        }

        // No filesystem effects until every database operation commits.
        foreach ($memberPhotos as $memberPhoto) {
            $memberPhoto->delete();
        }
        $familyPhoto->delete();

        return SlimUtils::renderJSON($response, ['success' => true]);
    })->add(DeleteRecordRoleAuthMiddleware::class);

    /**
     * @OA\Post(
     *     path="/family/{familyId}/donations/move",
     *     summary="Move all donations from this family to another (Finance role required)",
     *     tags={"Families"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="familyId", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\RequestBody(required=true,
     *         @OA\JsonContent(
     *             required={"targetFamilyId"},
     *             @OA\Property(property="targetFamilyId", type="integer", description="Family ID to move donations to")
     *         )
     *     ),
     *     @OA\Response(response=200, description="Donations moved"),
     *     @OA\Response(response=400, description="Invalid target family"),
     *     @OA\Response(response=403, description="Finance role required"),
     *     @OA\Response(response=404, description="Target family not found")
     * )
     */
    $group->post('/donations/move', function (Request $request, Response $response, array $args): Response {
        if (!AuthenticationManager::getCurrentUser()->isFinanceEnabled()) {
            return SlimUtils::renderErrorJSON($response, gettext('Finance permission required'), [], 403);
        }

        /** @var Family $family */
        $family = $request->getAttribute('family');
        $body = $request->getParsedBody();
        $targetFamilyId = (int) ($body['targetFamilyId'] ?? 0);

        if ($targetFamilyId <= 0 || $targetFamilyId === $family->getId()) {
            throw new \Slim\Exception\HttpBadRequestException($request, gettext('Invalid target family'));
        }

        $targetFamily = FamilyQuery::create()->findPk($targetFamilyId);
        if ($targetFamily === null) {
            throw new HttpNotFoundException($request, gettext('Target family not found'));
        }

        try {
            $movedCount = GivingAttributionService::forCurrentUser()->moveFamilyDonations((int) $family->getId(), $targetFamilyId);
        } catch (\UnexpectedValueException $exception) {
            throw new HttpNotFoundException($request, $exception->getMessage());
        }

        return SlimUtils::renderJSON($response, [
            'success' => true,
            'movedCount' => $movedCount,
        ]);
    });
})->add(FamilyMiddleware::class);
