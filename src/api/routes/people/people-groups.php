<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\model\ChurchCRM\Base\ListOptionQuery;
use ChurchCRM\model\ChurchCRM\EventAudienceQuery;
use ChurchCRM\model\ChurchCRM\EventTypeQuery;
use ChurchCRM\model\ChurchCRM\Group;
use ChurchCRM\model\ChurchCRM\GroupQuery;
use ChurchCRM\model\ChurchCRM\Map\GroupTableMap;
use ChurchCRM\model\ChurchCRM\Map\PersonTableMap;
use ChurchCRM\model\ChurchCRM\Note;
use ChurchCRM\model\ChurchCRM\Person2group2roleP2g2rQuery;
use ChurchCRM\model\ChurchCRM\RecordPropertyQuery;
use ChurchCRM\model\ChurchCRM\VolunteerMinistryQuery;
use ChurchCRM\Plugin\Hook\HookManager;
use ChurchCRM\Plugin\Hooks;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Propel;
use ChurchCRM\Service\GroupService;
use ChurchCRM\Service\CustomFieldService;
use ChurchCRM\Service\PersonService;
use ChurchCRM\Service\SundaySchoolService;
use ChurchCRM\Slim\Middleware\Api\GroupMiddleware;
use ChurchCRM\Slim\Middleware\Api\PersonMiddleware;
use ChurchCRM\Slim\Middleware\InputSanitizationMiddleware;
use ChurchCRM\Slim\Middleware\Request\Auth\EmailRoleAuthMiddleware;
use ChurchCRM\Slim\Middleware\Request\Auth\ManageGroupOrSundaySchoolRoleAuthMiddleware;
use ChurchCRM\Slim\Middleware\Request\Auth\ManageGroupRoleAuthMiddleware;
use ChurchCRM\Slim\Middleware\Request\Setting\SundaySchoolEnabledMiddleware;
use ChurchCRM\Slim\SlimUtils;
use ChurchCRM\Utils\CsvExporter;
use ChurchCRM\Volunteer\Service\VolunteerClassLinkService;
use ChurchCRM\Volunteer\VolunteerException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpNotFoundException;
use Slim\Routing\RouteCollectorProxy;

/**
 * Return the set of person IDs that have a given property assigned (e.g. "Do Not SMS").
 * The property is identified by a SystemConfig key that stores the property ID.
 *
 * @return array<int, true> personId => true
 */
function _getExcludedPersonIdSet(string $configKey): array
{
    $propertyId = (int) SystemConfig::getValue($configKey);
    if ($propertyId <= 0) {
        return [];
    }
    $set = [];
    foreach (RecordPropertyQuery::create()->filterByPropertyId($propertyId)->find() as $r) {
        $set[(int) $r->getRecordId()] = true;
    }
    return $set;
}

/**
 * Build a standard phone-response array from a list of phone strings.
 *
 * @param string[] $phoneList
 * @return array{phones: string[], displayList: string}
 */
/**
 * Volunteer v2 (D19): a group that is a ministry's volunteer pool is renamed and
 * removed from that ministry, never from here.
 *
 * Returns a `409` response for such a group, or null for an ordinary one — so the
 * two handlers that must refuse read as one `if` rather than as a copied block.
 *
 * This is not decoration on top of a model rule: `Group::preDelete()` throws for a
 * managed group outside the Volunteer v2 managed-write context, so without this the
 * caller would get a 500 out of the ORM instead of a sentence saying where to go.
 * Adding and removing MEMBERS is deliberately not affected — the Groups module
 * stays the place anyone with Manage Groups edits any roster.
 */
function _renderManagedGroupConflict(Response $response, Group $group): ?Response
{
    if ($group->getMinistryId() === null) {
        return null;
    }

    $ministry = VolunteerMinistryQuery::create()->findPk((int) $group->getMinistryId());
    $ministryName = $ministry === null ? '' : (string) $ministry->getName();

    return SlimUtils::renderErrorJSON(
        $response,
        sprintf(
            gettext('This group is the volunteer pool of %s and is managed from that ministry.'),
            $ministryName
        ),
        ['ministryId' => (int) $group->getMinistryId(), 'ministryName' => $ministryName],
        409
    );
}

/**
 * Volunteer v2 (D23): the Teacher role of a Sunday School class linked
 * to a volunteer team is given and taken by that team's qualifications. Any write here
 * that would add, remove or change a role to or from Teacher answers 409 with the
 * ministry and team to go to; student writes are untouched.
 *
 * Checked before the write so the API can return the specific conflict response
 * with guidance to the ministry and team responsible for the Teacher role.
 */
function _renderTeacherRoleConflict(Response $response, ?VolunteerException $conflict): ?Response
{
    if ($conflict === null) {
        return null;
    }

    return SlimUtils::renderErrorJSON($response, $conflict->getMessage(), $conflict->getExtra(), 409);
}

/** The person's current role in the group, or null when they are not a member. */
function _currentGroupRoleId(int $groupId, int $personId): ?int
{
    $roleId = Person2group2roleP2g2rQuery::create()
        ->filterByGroupId($groupId)
        ->filterByPersonId($personId)
        ->select(['RoleId'])
        ->findOne();

    return $roleId === null ? null : (int) $roleId;
}

function _buildPhoneResponse(array $phoneList): array
{
    return [
        'phones'      => $phoneList,
        'displayList' => implode(', ', $phoneList),
    ];
}

$app->group('/groups', function (RouteCollectorProxy $group): void {
    /**
     * @OA\Get(
     *     path="/groups/",
     *     summary="List all groups",
     *     tags={"Groups"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Response(response=200, description="Array of all groups",
     *         @OA\JsonContent(type="array", @OA\Items(ref="#/components/schemas/Group"))
     *     )
     * )
     */
    $group->get('/', function (Request $request, Response $response): Response {
        $groups = GroupQuery::create()->orderByName()->find();

        // Pre-fetch group type names (list option ID = 3)
        $typeNames = [];
        foreach (ListOptionQuery::create()->filterById(3)->find() as $opt) {
            $typeNames[(int) $opt->getOptionId()] = $opt->getOptionName();
        }

        // Pre-fetch role names per role-list ID
        $allRoleListIds = [];
        foreach ($groups as $g) {
            $allRoleListIds[] = $g->getRoleListId();
        }
        $rolesByListId = [];
        if ($allRoleListIds !== []) {
            foreach (ListOptionQuery::create()->filterById($allRoleListIds)->orderByOptionSequence()->find() as $opt) {
                $rolesByListId[(int) $opt->getId()][] = $opt->getOptionName();
            }
        }

        // Pre-fetch member counts per group
        $memberCounts = [];
        foreach (Person2group2roleP2g2rQuery::create()
            ->addAsColumn('cnt', 'COUNT(*)')
            ->select(['GroupId', 'cnt'])
            ->groupByGroupId()
            ->find() as $row) {
            $memberCounts[(int) $row['GroupId']] = (int) $row['cnt'];
        }

        // Volunteer v2 (D19): a group owned by a ministry is edited and deleted from
        // that ministry, never here. Resolved in ONE query for the whole list rather
        // than one per row, and always present on the wire (null when there is no
        // owner) so a client never has to treat a missing key as "not managed".
        $ministryNames = [];
        $ministryIds = [];
        foreach ($groups as $g) {
            if ($g->getMinistryId() !== null) {
                $ministryIds[(int) $g->getMinistryId()] = true;
            }
        }
        if ($ministryIds !== []) {
            foreach (VolunteerMinistryQuery::create()->findPks(array_keys($ministryIds)) as $ministry) {
                $ministryNames[(int) $ministry->getId()] = (string) $ministry->getName();
            }
        }

        $result = [];
        foreach ($groups as $g) {
            $data = $g->toArray();
            $data['groupType'] = $typeNames[(int) $g->getType()] ?? '';
            $data['viewUri'] = $g->getViewURI();
            $data['memberCount'] = $memberCounts[(int) $g->getId()] ?? 0;
            $data['roles'] = $rolesByListId[(int) $g->getRoleListId()] ?? [];
            $ministryId = $g->getMinistryId() === null ? null : (int) $g->getMinistryId();
            $data['ministryId'] = $ministryId;
            $data['ministryName'] = $ministryId === null ? null : ($ministryNames[$ministryId] ?? null);
            $result[] = $data;
        }

        return SlimUtils::renderJSON($response, $result);
    });

    /**
     * @OA\Get(
     *     path="/groups/calendars",
     *     summary="Get groups formatted for calendar display",
     *     tags={"Groups"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Response(response=200, description="Groups with type, groupID, and name fields",
     *         @OA\JsonContent(type="array", @OA\Items(
     *             @OA\Property(property="type", type="string", example="group"),
     *             @OA\Property(property="groupID", type="integer"),
     *             @OA\Property(property="name", type="string")
     *         ))
     *     )
     * )
     */
    // get the group for the calendar, it's planned to only have the personan calendar and the calendar groups the user belongs to
    $group->get('/calendars', function (Request $request, Response $response, array $args): Response {
        $groups = GroupQuery::create()->orderByName()->find();

        $return = [];
        foreach ($groups as $group) {
            $values['type'] = 'group';
            $values['groupID'] = $group->getID();
            $values['name'] = $group->getName();

            $return[] = $values;
        }

        return SlimUtils::renderJSON($response, $return);
    });

    /**
     * @OA\Get(
     *     path="/groups/groupsInCart",
     *     summary="Get IDs of groups whose all members are in the session cart",
     *     tags={"Groups"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Response(response=200, description="Group IDs where every member is in the cart",
     *         @OA\JsonContent(@OA\Property(property="groupsInCart", type="array", @OA\Items(type="integer")))
     *     )
     * )
     */
    $group->get('/groupsInCart', function (Request $request, Response $response, array $args): Response {
        $groupsInCart = [];
        $groups = GroupQuery::create()->find();
        foreach ($groups as $group) {
            if ($group->checkAgainstCart()) {
                $groupsInCart[] = $group->getId();
            }
        }
        return SlimUtils::renderJSON($response, ['groupsInCart' => $groupsInCart]);
    });

    /**
     * @OA\Get(
     *     path="/groups/{groupID}",
     *     summary="Get a single group by ID",
     *     tags={"Groups"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="groupID", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Group object",
     *         @OA\JsonContent(ref="#/components/schemas/Group")
     *     ),
     *     @OA\Response(response=404, description="Group not found")
     * )
     */
    $group->get(
        '/{groupID:[0-9]+}',
        fn (Request $request, Response $response, array $args): Response => SlimUtils::renderJSON(
            $response,
            $request->getAttribute('group')->toArray()
        )
    )->add(GroupMiddleware::class);

    /**
     * @OA\Get(
     *     path="/groups/{groupID}/cartStatus",
     *     summary="Check whether all members of a group are in the session cart",
     *     tags={"Groups"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="groupID", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Cart status for the group",
     *         @OA\JsonContent(@OA\Property(property="isInCart", type="boolean"))
     *     )
     * )
     */
    $group->get(
        '/{groupID:[0-9]+}/cartStatus',
        fn (Request $request, Response $response, array $args): Response => SlimUtils::renderJSON(
            $response,
            ['isInCart' => $request->getAttribute('group')->checkAgainstCart()]
        )
    )->add(GroupMiddleware::class);

    /**
     * @OA\Get(
     *     path="/groups/{groupID}/members",
     *     operationId="getGroupMembers",
     *     summary="Get members of a group with resolved addresses and home phones",
     *     tags={"Groups"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="groupID", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Group members with personal contact details falling back to family values",
     *         @OA\JsonContent(@OA\Property(property="Person2group2roleP2g2rs", type="array", @OA\Items(type="object",
     *             @OA\Property(property="Person", type="object",
     *                 @OA\Property(property="BirthYear", type="integer", nullable=true, description="Null for a hidden birth year when the viewer lacks Edit Records"),
     *                 @OA\Property(property="Family", ref="#/components/schemas/Family", description="Present when the person is in a family"),
     *                 @OA\Property(property="HomePhone", type="string", description="Personal home phone, falling back to the family home phone")
     *             )
     *         )))
     *     )
     * )
     */
    $group->get('/{groupID:[0-9]+}/members', function (Request $request, Response $response, array $args): Response {
        $members = (new GroupService())->getGroupMemberDetails((int) $args['groupID'], AuthenticationManager::getCurrentUser());
        return SlimUtils::renderJSON($response, ['Person2group2roleP2g2rs' => $members]);
    });

    /**
     * @OA\Get(
     *     path="/groups/{groupID}/events",
     *     summary="Get group member-role memberships (events/roles per member)",
     *     tags={"Groups"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="groupID", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Person-to-group-to-role membership records")
     * )
     */
    $group->get('/{groupID:[0-9]+}/events', function (Request $request, Response $response, array $args): Response {
        $groupID = $args['groupID'];
        $members = Person2group2roleP2g2rQuery::create()
            ->joinWithPerson()
            ->findByGroupId($groupID);
        $rows = $members->toArray();
        // The collection dump carries each member's raw birth year; the members
        // route above applies the Hide Age rule per viewer (GroupService::
        // getGroupMemberDetails), and this twin must answer the same way.
        $viewer = AuthenticationManager::getCurrentUser();
        $visibleBirthYears = [];
        foreach ($members as $membership) {
            $person = $membership->getPerson();
            if ($person !== null) {
                $visibleBirthYears[(int) $person->getId()] = $person->getVisibleBirthYear($viewer);
            }
        }
        foreach ($rows as &$row) {
            if (isset($row['Person']['Id'], $row['Person']['BirthYear'])) {
                $row['Person']['BirthYear'] = $visibleBirthYears[(int) $row['Person']['Id']] ?? $row['Person']['BirthYear'];
            }
        }
        unset($row);
        return SlimUtils::renderJSON($response, $rows);
    });

    /**
     * @OA\Get(
     *     path="/groups/{groupID}/roles",
     *     summary="Get the role options for a group",
     *     tags={"Groups"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="groupID", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Array of role list options for the group")
     * )
     */
    $group->get('/{groupID:[0-9]+}/roles', function (Request $request, Response $response, array $args): Response {
        $group = $request->getAttribute('group');
        $roles = ListOptionQuery::create()->filterById($group->getRoleListId())->find();
        return SlimUtils::renderJSON($response, $roles->toArray());
    })->add(GroupMiddleware::class);

    /**
     * @OA\Get(
     *     path="/groups/{groupID}/phones",
     *     summary="Get cell phone numbers for group members (respects Do Not SMS)",
     *     tags={"Groups"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="groupID", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Phone contact info for the group",
     *         @OA\JsonContent(
     *             @OA\Property(property="phones", type="array", @OA\Items(type="string"), description="Raw phone numbers"),
     *             @OA\Property(property="displayList", type="string", description="Comma-separated display string")
     *         )
     *     )
     * )
     */
    $group->get('/{groupID:[0-9]+}/phones', function (Request $request, Response $response, array $args): Response {
        try {
            $groupID = (int) $args['groupID'];

            $doNotSmsSet = _getExcludedPersonIdSet('iDoNotSmsPropertyId');

            $memberships = Person2group2roleP2g2rQuery::create()
                ->filterByGroupId($groupID)
                ->innerJoinWithPerson()
                ->find();

            $group = $request->getAttribute('group');
            $roleNameMap = [];
            foreach (ListOptionQuery::create()->filterById($group->getRoleListId())->find() as $opt) {
                $roleNameMap[(int) $opt->getOptionId()] = $opt->getOptionName();
            }

            $phonesSeen = [];
            $phones     = [];
            $rolePhones = [];
            foreach ($memberships as $membership) {
                $person = $membership->getPerson();
                if ($person === null) {
                    continue;
                }
                if ($person->isDeceased()) {
                    continue;
                }
                $personId = (int) $person->getId();
                if (isset($doNotSmsSet[$personId])) {
                    continue;
                }
                $phone = (string) $person->getCellPhone();
                if (empty($phone) || isset($phonesSeen[$phone])) {
                    continue;
                }
                $phonesSeen[$phone] = true;
                $phones[]           = $phone;
                $roleName = $roleNameMap[(int) $membership->getRoleId()] ?? gettext('Member');
                $rolePhones[$roleName][] = $phone;
            }

            $roles = [];
            foreach ($rolePhones as $name => $rPhones) {
                $roles[$name] = _buildPhoneResponse($rPhones);
            }

            return SlimUtils::renderJSON($response, array_merge(
                _buildPhoneResponse($phones),
                ['roles' => $roles],
            ));
        } catch (\Exception $e) {
            return SlimUtils::renderErrorJSON($response, gettext('Failed to retrieve phone numbers'), [], 500, $e, $request);
        }
    })->add(GroupMiddleware::class);

    /**
     * @OA\Get(
     *     path="/groups/{groupID}/sundayschool/phones",
     *     summary="Get cell phone numbers for a Sunday School class, segmented by role",
     *     tags={"Groups"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="groupID", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Phone contact info segmented by role (all/teachers/parents)",
     *         @OA\JsonContent(
     *             @OA\Property(property="all",      type="object"),
     *             @OA\Property(property="teachers", type="object"),
     *             @OA\Property(property="students", type="object"),
     *             @OA\Property(property="parents",  type="object")
     *         )
     *     )
     * )
     */
    $group->get('/{groupID:[0-9]+}/sundayschool/phones', function (Request $request, Response $response, array $args): Response {
        try {
            $groupID             = (int) $args['groupID'];
            $sundaySchoolService = new SundaySchoolService();

            $rsTeachers        = $sundaySchoolService->getClassByRole($groupID, 'Teacher');
            $thisClassChildren = $sundaySchoolService->getKidsFullDetails($groupID);

            $doNotSmsSet = _getExcludedPersonIdSet('iDoNotSmsPropertyId');

            $teacherPhones = [];
            $parentPhones  = [];
            $studentPhones = [];
            $teacherPhonesSeen = [];
            $studentPhonesSeen = [];
            $parentPhonesSeen  = [];

            foreach ($rsTeachers as $teacher) {
                if (isset($doNotSmsSet[(int) $teacher->getId()])) {
                    continue;
                }
                $phone = (string) $teacher->getCellPhone();
                if (!empty($phone) && !isset($teacherPhonesSeen[$phone])) {
                    $teacherPhonesSeen[$phone] = true;
                    $teacherPhones[]           = $phone;
                }
            }
            foreach ($thisClassChildren as $child) {
                // Student's own cell phone
                $kidId = (int) ($child['kidId'] ?? 0);
                if ($kidId > 0 && !isset($doNotSmsSet[$kidId])) {
                    $studentPhone = (string) ($child['mobilePhone'] ?? '');
                    if (!empty($studentPhone) && !isset($studentPhonesSeen[$studentPhone])) {
                        $studentPhonesSeen[$studentPhone] = true;
                        $studentPhones[]                  = $studentPhone;
                    }
                }
                // Parent phones
                foreach (['dadId' => 'dadCellPhone', 'momId' => 'momCellPhone'] as $idField => $phoneField) {
                    $parentId = (int) ($child[$idField] ?? 0);
                    if ($parentId > 0 && isset($doNotSmsSet[$parentId])) {
                        continue;
                    }
                    $phone = (string) ($child[$phoneField] ?? '');
                    if (!empty($phone) && !isset($parentPhonesSeen[$phone])) {
                        $parentPhonesSeen[$phone] = true;
                        $parentPhones[]           = $phone;
                    }
                }
            }

            // Merge and dedup across segments for 'all'
            $allPhones = array_values(array_unique(array_merge($teacherPhones, $studentPhones, $parentPhones)));

            return SlimUtils::renderJSON($response, [
                'all'      => _buildPhoneResponse($allPhones),
                'teachers' => _buildPhoneResponse($teacherPhones),
                'students' => _buildPhoneResponse($studentPhones),
                'parents'  => _buildPhoneResponse($parentPhones),
            ]);
        } catch (\Exception $e) {
            return SlimUtils::renderErrorJSON($response, gettext('Failed to retrieve phone numbers'), [], 500, $e, $request);
        }
    })->add(GroupMiddleware::class);

    /**
     * @OA\Get(
     *     path="/groups/{groupID}/emails",
     *     summary="Get mailing email addresses for group members grouped by role",
     *     description="Returns member email addresses for all group members, excluding those with the DoNotEmail property. sToEmailAddress is a system setting added by the composer, not returned here.",
     *     tags={"Groups"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="groupID", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Email addresses for the group",
     *         @OA\JsonContent(
     *             @OA\Property(property="emails", type="array", @OA\Items(type="string"),
     *                 description="All unique member email addresses (does not include sToEmailAddress)"),
     *             @OA\Property(property="byRole", type="object",
     *                 description="Emails grouped by group role name",
     *                 @OA\AdditionalProperties(type="array", @OA\Items(type="string"))),
     *             @OA\Property(property="recipients", type="array", description="The same people with ids, for POST /api/email/send",
     *                 @OA\Items(type="object",
     *                     @OA\Property(property="personId", type="integer"),
     *                     @OA\Property(property="familyId", type="integer", nullable=true),
     *                     @OA\Property(property="name", type="string"),
     *                     @OA\Property(property="email", type="string")))
     *         )
     *     ),
     *     @OA\Response(response=401, description="Unauthorized"),
     *     @OA\Response(response=403, description="Email permission required"),
     *     @OA\Response(response=404, description="Group not found")
     * )
     */
    $group->get('/{groupID:[0-9]+}/emails', function (Request $request, Response $response, array $args): Response {
        try {
            // GroupMiddleware already loaded and validated the Group — reuse it to avoid an extra DB query.
            $groupEntity = $request->getAttribute('group');
            $personService = new PersonService();
            return SlimUtils::renderJSON($response, $personService->getGroupMailingEmails($groupEntity));
        } catch (\Throwable $e) {
            return SlimUtils::renderErrorJSON($response, gettext('Failed to retrieve email addresses'), [], 500, $e, $request);
        }
    })->add(GroupMiddleware::class)->add(EmailRoleAuthMiddleware::class);

    /**
     * @OA\Get(
     *     path="/groups/{groupID}/sundayschool/emails",
     *     summary="Get email addresses for a Sunday School class, segmented by role",
     *     tags={"Groups"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="groupID", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Email contact info segmented by role (teachers/parents/kids)",
     *         @OA\JsonContent(
     *             @OA\Property(property="emails", type="array", @OA\Items(type="string"), description="All unique addresses"),
     *             @OA\Property(property="byRole", type="object", description="Emails grouped by Teachers / Parents / Kids",
     *                 @OA\AdditionalProperties(type="array", @OA\Items(type="string"))),
     *             @OA\Property(property="recipients", type="array", description="The same people with ids, for POST /api/email/send",
     *                 @OA\Items(type="object",
     *                     @OA\Property(property="personId", type="integer"),
     *                     @OA\Property(property="familyId", type="integer", nullable=true),
     *                     @OA\Property(property="name", type="string"),
     *                     @OA\Property(property="email", type="string"))),
     *             @OA\Property(property="all", type="string", description="Legacy CSV of all addresses"),
     *             @OA\Property(property="teachers", type="string", description="Legacy CSV"),
     *             @OA\Property(property="parents", type="string", description="Legacy CSV"),
     *             @OA\Property(property="kids", type="string", description="Legacy CSV")
     *         )
     *     ),
     *     @OA\Response(response=401, description="Unauthorized"),
     *     @OA\Response(response=403, description="Email permission required"),
     *     @OA\Response(response=404, description="Group not found")
     * )
     */
    $group->get('/{groupID:[0-9]+}/sundayschool/emails', function (Request $request, Response $response, array $args): Response {
        try {
            $groupID = (int) $args['groupID'];
            $doNotEmailSet = _getExcludedPersonIdSet('iDoNotEmailPropertyId');
            $sundaySchoolService = new SundaySchoolService();

            $rsTeachers = $sundaySchoolService->getClassByRole($groupID, 'Teacher');
            $thisClassChildren = $sundaySchoolService->getKidsFullDetails($groupID);

            $teacherEmails = [];
            $parentEmails = [];
            $kidEmails = [];
            $recipients = [];
            $emailsSeen = [];

            // One entry per unique address, with the person id so the composer can send by id.
            $addRecipient = static function (int $personId, string $name, string $email) use (&$recipients, &$emailsSeen): bool {
                $key = strtolower($email);
                if ($email === '' || isset($emailsSeen[$key])) {
                    return false;
                }
                $emailsSeen[$key] = true;
                $recipients[] = ['personId' => $personId, 'familyId' => null, 'name' => $name, 'email' => $email];

                return true;
            };

            foreach ($rsTeachers as $teacher) {
                if (isset($doNotEmailSet[(int) $teacher->getId()])) {
                    continue;
                }
                $email = trim((string) $teacher->getEmail());
                if ($addRecipient((int) $teacher->getId(), $teacher->getFullName(), $email)) {
                    $teacherEmails[] = $email;
                }
            }

            foreach ($thisClassChildren as $child) {
                $kidId = (int) ($child['kidId'] ?? 0);
                if ($kidId > 0 && !isset($doNotEmailSet[$kidId])) {
                    $kidEmail = trim((string) ($child['kidEmail'] ?? ''));
                    $kidName = trim(($child['firstName'] ?? '') . ' ' . ($child['LastName'] ?? ''));
                    if ($addRecipient($kidId, $kidName, $kidEmail)) {
                        $kidEmails[] = $kidEmail;
                    }
                }

                foreach (['dad', 'mom'] as $parent) {
                    $parentId = (int) ($child[$parent . 'Id'] ?? 0);
                    if ($parentId <= 0 || isset($doNotEmailSet[$parentId])) {
                        continue;
                    }
                    $email = trim((string) ($child[$parent . 'Email'] ?? ''));
                    $parentName = trim(($child[$parent . 'FirstName'] ?? '') . ' ' . ($child[$parent . 'LastName'] ?? ''));
                    if ($addRecipient($parentId, $parentName, $email)) {
                        $parentEmails[] = $email;
                    }
                }
            }

            // Merge and dedup across segments for 'all'
            $allEmails = array_values(array_unique(array_merge($teacherEmails, $parentEmails, $kidEmails)));

            // New array-shape response (used by email-composer modal)
            $byRole = [];
            if ($teacherEmails !== []) {
                $byRole[gettext('Teachers')] = $teacherEmails;
            }
            if ($parentEmails !== []) {
                $byRole[gettext('Parents')] = $parentEmails;
            }
            if ($kidEmails !== []) {
                $byRole[gettext('Kids')] = $kidEmails;
            }

            return SlimUtils::renderJSON($response, [
                // New canonical shape consumed by the email-composer modal
                'emails'     => $allEmails,
                'byRole'     => $byRole,
                'recipients' => $recipients,
                // Legacy CSV fields retained for backward compatibility
                'all'      => implode(',', $allEmails),
                'teachers' => implode(',', $teacherEmails),
                'parents'  => implode(',', $parentEmails),
                'kids'     => implode(',', $kidEmails),
            ]);
        } catch (\Throwable $e) {
            return SlimUtils::renderErrorJSON($response, gettext('Failed to retrieve email addresses'), [], 500, $e, $request);
        }
    })->add(GroupMiddleware::class)->add(EmailRoleAuthMiddleware::class);

    /**
     * @OA\Get(
     *     path="/groups/sundayschool/export/email",
     *     summary="Export people emails with group memberships as CSV",
     *     tags={"Groups"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Response(response=200, description="CSV file with people emails and group role memberships"),
     *     @OA\Response(response=403, description="ManageGroups role required")
     * )
     */
    $group->get('/sundayschool/export/email', function (Request $request, Response $response): Response {
        $personService = new PersonService();
        $sundaySchoolService = new SundaySchoolService();

        $groups = GroupQuery::create()
            ->filterByActive(true)
            ->filterByIncludeInEmailExport(true)
            ->find();

        // Build header columns
        $headers = ['CRM ID', 'FirstName', 'LastName', 'Email'];
        foreach ($groups as $g) {
            $headers[] = $g->getName();
        }

        // Collect Sunday School parent IDs per group
        $sundaySchoolsParents = [];
        foreach ($groups as $g) {
            if ($g->isSundaySchool()) {
                $kids = $sundaySchoolService->getKidsFullDetails($g->getId());
                $parentIds = [];
                foreach ($kids as $kid) {
                    if ($kid['dadId'] !== null) {
                        $parentIds[] = (int) $kid['dadId'];
                    }
                    if ($kid['momId'] !== null) {
                        $parentIds[] = (int) $kid['momId'];
                    }
                }
                $sundaySchoolsParents[$g->getId()] = $parentIds;
            }
        }

        $dateFormat = SystemConfig::getValue('sDateFilenameFormat');
        $filename = 'EmailExport-' . date($dateFormat) . '.csv';

        $exporter = new CsvExporter();
        $exporter->insertHeaders($headers);

        // Cache the result to avoid reloading if called multiple times
        $allPeopleWithGroups = $personService->getPeopleEmailsAndGroups();
        foreach ($allPeopleWithGroups as $person) {
            $row = [
                $person['id'],
                $person['firstName'],
                $person['lastName'],
                $person['email'],
            ];

            foreach ($groups as $g) {
                $groupRole = $person[$g->getName()] ?? '';
                if ($groupRole === '' && $g->isSundaySchool()) {
                    if (in_array((int) $person['id'], $sundaySchoolsParents[$g->getId()], true)) {
                        $groupRole = 'Parent';
                    }
                }
                $row[] = $groupRole;
            }
            $exporter->insertRow($row);
        }

        $response = $response->withHeader('Content-Type', 'text/csv; charset=UTF-8');
        $response = $response->withHeader('Content-Disposition', 'attachment; filename="' . $filename . '"');
        $response->getBody()->write($exporter->getContent());

        return $response;
    })->add(ManageGroupRoleAuthMiddleware::class);

    /**
     * @OA\Get(
     *     path="/groups/sundayschool/export/classlist",
     *     summary="Export Sunday School class roster as CSV",
     *     tags={"Groups"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Response(response=200, description="CSV file with class members, parents, and contact info"),
     *     @OA\Response(response=403, description="ManageGroups role required or Sunday School disabled")
     * )
     */
    $group->get('/sundayschool/export/classlist', function (Request $request, Response $response): Response {
        $headers = [
            'Class', 'Role', 'First Name', 'Last Name', 'Birth Date',
            'Mobile', 'Home Phone', 'Home Address',
            'Dad Name', 'Dad Mobile', 'Dad Email',
            'Mom Name', 'Mom Mobile', 'Mom Email',
            'Properties',
        ];

        $rows = [];
        $viewer = AuthenticationManager::getCurrentUser();
        $groups = GroupQuery::create()
            ->orderByName(Criteria::ASC)
            ->filterByType(4)
            ->find();

        foreach ($groups as $g) {
            $groupRoleMemberships = Person2group2roleP2g2rQuery::create()
                ->joinWithPerson()
                ->orderBy(PersonTableMap::COL_PER_LASTNAME)
                ->_and()->orderBy(PersonTableMap::COL_PER_FIRSTNAME)
                ->findByGroupId($g->getId());

            foreach ($groupRoleMemberships as $membership) {
                $groupRole = ListOptionQuery::create()
                    ->filterById($g->getRoleListId())
                    ->filterByOptionId($membership->getRoleId())
                    ->findOne();

                $roleName = $groupRole ? $groupRole->getOptionName() : '';
                $member = $membership->getPerson();
                $family = $member->getFamily();

                $address = '';
                $dadName = '';
                $dadCell = '';
                $dadEmail = '';
                $momName = '';
                $momCell = '';
                $momEmail = '';

                if ($family !== null) {
                    $address = $family->getAddress();

                    if ($roleName === 'Student') {
                        foreach ($family->getAdults() as $adult) {
                            if ($adult->getGender() === 1) {
                                $dadName = $adult->getFirstName() . ' ' . $adult->getLastName();
                                $dadCell = $adult->getCellPhone();
                                $dadEmail = $adult->getEmail();
                            } elseif ($adult->getGender() === 2) {
                                $momName = $adult->getFirstName() . ' ' . $adult->getLastName();
                                $momCell = $adult->getCellPhone();
                                $momEmail = $adult->getEmail();
                            }
                        }
                    }
                }

                $props = $roleName === 'Student' ? implode(', ', $member->getPropertiesString()) : '';

                $birthDate = '';
                $birthYear = $member->getVisibleBirthYear($viewer);
                $birthMonth = $member->getBirthMonth();
                $birthDay = $member->getBirthDay();
                if (!empty($birthYear)) {
                    $date = \DateTime::createFromFormat('Y-m-d', $birthYear . '-' . $birthMonth . '-' . $birthDay);
                    if ($date !== false) {
                        $birthDate = $date->format(SystemConfig::getValue('sDateFormatLong'));
                    }
                }

                $rows[] = [
                    $g->getName(),
                    $roleName,
                    $member->getFirstName(),
                    $member->getLastName(),
                    $birthDate,
                    $member->getCellPhone(),
                    $member->getHomePhone(),
                    $address,
                    $dadName,
                    $dadCell,
                    $dadEmail,
                    $momName,
                    $momCell,
                    $momEmail,
                    $props,
                ];
            }
        }

        $dateFormat = SystemConfig::getValue('sDateFilenameFormat');
        $filename = 'SundaySchool-' . date($dateFormat) . '.csv';

        $exporter = new CsvExporter();
        $exporter->insertHeaders($headers);
        $exporter->insertRows($rows);

        $response = $response->withHeader('Content-Type', 'text/csv; charset=UTF-8');
        $response = $response->withHeader('Content-Disposition', 'attachment; filename="' . $filename . '"');
        $response->getBody()->write($exporter->getContent());

        return $response;
    })->add(new SundaySchoolEnabledMiddleware())->add(ManageGroupOrSundaySchoolRoleAuthMiddleware::class);
});

$app->group('/groups', function (RouteCollectorProxy $group): void {
    /**
     * @OA\Post(
     *     path="/groups/",
     *     summary="Create a new group (ManageGroupRole role required)",
     *     tags={"Groups"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\RequestBody(required=true,
     *         @OA\JsonContent(
     *             required={"groupName"},
     *             @OA\Property(property="groupName", type="string"),
     *             @OA\Property(property="description", type="string"),
     *             @OA\Property(property="isSundaySchool", type="boolean"),
     *             @OA\Property(property="groupType", type="integer")
     *         )
     *     ),
     *     @OA\Response(response=200, description="Newly created group object",
     *         @OA\JsonContent(ref="#/components/schemas/Group")
     *     ),
     *     @OA\Response(response=403, description="ManageGroupRole role required")
     * )
     */
    $group->post('/', function (Request $request, Response $response, array $args): Response {
        $groupSettings = $request->getParsedBody();
        $group = new Group();
        if ($groupSettings['isSundaySchool'] ?? false) {
            $group->makeSundaySchool();
        }
        $group->setName($groupSettings['groupName']);
        $group->setDescription($groupSettings['description'] ?? '');
        // Only set the explicit group type if it was provided in the request.
        // This prevents overwriting types set by helper methods like makeSundaySchool().
        if (isset($groupSettings['groupType'])) {
            $group->setType($groupSettings['groupType']);
        }
        if (!AuthenticationManager::getCurrentUser()->canManageGroup($group)) {
            return SlimUtils::renderErrorJSON($response, gettext('User must have ManageGroups permission'), [], 403);
        }
        $group->save();
        return SlimUtils::renderJSON($response, $group->toArray());
    })->add(new InputSanitizationMiddleware(['groupName' => 'text', 'description' => 'text']));

    /**
     * @OA\Post(
     *     path="/groups/{groupID}",
     *     summary="Update group name, type, and description (ManageGroupRole role required)",
     *     tags={"Groups"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="groupID", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\RequestBody(required=true,
     *         @OA\JsonContent(
     *             @OA\Property(property="groupName", type="string"),
     *             @OA\Property(property="groupType", type="integer"),
     *             @OA\Property(property="description", type="string")
     *         )
     *     ),
     *     @OA\Response(response=200, description="Updated group object",
     *         @OA\JsonContent(ref="#/components/schemas/Group")
     *     ),
     *     @OA\Response(response=403, description="ManageGroupRole role required"),
     *     @OA\Response(response=409, description="The group is a volunteer ministry's pool and is managed from that ministry (Volunteer v2, D19), or is a Sunday School class linked to a volunteer team and would stop being one (D23)")
     * )
     */
    $group->post('/{groupID:[0-9]+}', function (Request $request, Response $response, array $args): Response {
        $input = $request->getParsedBody();
        $group = $request->getAttribute('group');
        $managed = _renderManagedGroupConflict($response, $group);
        if ($managed !== null) {
            return $managed;
        }
        if (isset($input['groupType']) && (int) $input['groupType'] !== (int) $group->getType()) {
            if (!AuthenticationManager::getCurrentUser()->isManageGroupsEnabled()) {
                return SlimUtils::renderErrorJSON($response, gettext('User must have ManageGroups permission'), [], 403);
            }
            $linked = _renderTeacherRoleConflict($response, VolunteerClassLinkService::findClassTypeLock((int) $group->getId()));
            if ($linked !== null) {
                return $linked;
            }
        }
        $group->setName($input['groupName']);
        $group->setType($input['groupType']);
        $group->setDescription($input['description'] ?? '');
        $group->save();
        return SlimUtils::renderJSON($response, $group->toArray());
    })->add(GroupMiddleware::class)
      ->add(new InputSanitizationMiddleware(['groupName' => 'text', 'description' => 'text']));

    /**
     * @OA\Delete(
     *     path="/groups/{groupID}",
     *     summary="Delete a group (ManageGroupRole role required)",
     *     description="Deletes a group. Members and custom properties are cascade-deleted. Returns 409 Conflict if the group is the audience for one or more events, is referenced by an event type — reassign those first — or is a volunteer ministry's pool, which is deleted with the ministry.",
     *     tags={"Groups"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="groupID", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Group deleted successfully"),
     *     @OA\Response(response=403, description="ManageGroupRole role required"),
     *     @OA\Response(response=409, description="Group is the audience for active events, referenced by event types, or is a volunteer ministry's pool (Volunteer v2, D19)")
     * )
     */
    $group->delete('/{groupID:[0-9]+}', function (Request $request, Response $response, array $args): Response {
        $group = $request->getAttribute('group');
        $managed = _renderManagedGroupConflict($response, $group);
        if ($managed !== null) {
            return $managed;
        }
        $groupId = (int) $group->getId();

        // Block if the group is attached to events (as audience or via event type default).
        // These references have independent meaning and must be reassigned first.
        $eventAudienceCount = EventAudienceQuery::create()->filterByGroupId($groupId)->count();
        $eventTypeCount = EventTypeQuery::create()->filterByGroupId($groupId)->count();

        if ($eventAudienceCount + $eventTypeCount > 0) {
            return SlimUtils::renderErrorJSON(
                $response,
                sprintf(
                    gettext('Cannot delete group: it is the audience for %d event(s) and the default group for %d event type(s). Reassign those first.'),
                    $eventAudienceCount,
                    $eventTypeCount
                ),
                [],
                409
            );
        }

        $connection = Propel::getWriteConnection(GroupTableMap::DATABASE_NAME);
        $connection->transaction(fn () => (new GroupService())->deleteGroup($group, $connection));
        if ($group->getHasSpecialProps()) {
            (new CustomFieldService())->dropGroupPropertyTable($groupId);
        }

        return SlimUtils::renderSuccessJSON($response);
    })->add(GroupMiddleware::class);

    /**
     * @OA\Delete(
     *     path="/groups/{groupID}/removeperson/{userID}",
     *     summary="Remove a person from a group (ManageGroupRole role required)",
     *     tags={"Groups"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="groupID", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="userID", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Person removed from group"),
     *     @OA\Response(response=403, description="ManageGroupRole role required"),
     *     @OA\Response(response=409, description="The person is a teacher of a Sunday School class whose teachers are managed by a volunteer team (Volunteer v2, D23)")
     * )
     */
    $group->delete('/{groupID:[0-9]+}/removeperson/{userID:[0-9]+}', function (Request $request, Response $response, array $args): Response {
        $person = $request->getAttribute('person');
        $group = $request->getAttribute('group');
        $groupId = (int) $group->getId();
        $personId = (int) $person->getId();
        $roleId = _currentGroupRoleId($groupId, $personId);
        $locked = _renderTeacherRoleConflict($response, VolunteerClassLinkService::findTeacherWriteConflict(
            $groupId,
            $roleId,
            null
        ));
        if ($locked !== null) {
            return $locked;
        }
        if ($roleId !== null) {
            (new GroupService())->removeUserFromGroup($groupId, $personId);
            HookManager::doAction(Hooks::GROUP_MEMBER_REMOVED, $personId, $group);
            $note = new Note();
            $note->setSystemText(Note::DELETED_FROM_GROUP, (string) $group->getName());
            $note->setType('group');
            $note->setEntered(AuthenticationManager::getCurrentUser()->getId());
            $note->setPerId($personId);
            $note->save();
        }
        return SlimUtils::renderSuccessJSON($response);
    })->add(new PersonMiddleware('userID'))->add(GroupMiddleware::class);

    /**
     * @OA\Post(
     *     path="/groups/{groupID}/addperson/{userID}",
     *     summary="Add a person to a group (ManageGroupRole role required)",
     *     tags={"Groups"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="groupID", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="userID", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\RequestBody(required=false,
     *         @OA\JsonContent(
     *             @OA\Property(property="RoleID", type="integer", description="Defaults to group default role if omitted")
     *         )
     *     ),
     *     @OA\Response(response=200, description="Updated membership records for the person in the group"),
     *     @OA\Response(response=400, description="Role does not belong to this group"),
     *     @OA\Response(response=403, description="ManageGroupRole role required"),
     *     @OA\Response(response=409, description="The role is Teacher, or the person is a teacher, of a Sunday School class whose teachers are managed by a volunteer team (Volunteer v2, D23)")
     * )
     */
    $group->post('/{groupID:[0-9]+}/addperson/{userID:[0-9]+}', function (Request $request, Response $response, array $args): Response {
        $groupID = $args['groupID'];
        $userID = $args['userID'];
        $person = $request->getAttribute('person');
        $input = $request->getParsedBody() ?? [];
        $group = $request->getAttribute('group');

        // An existing member keeps their role (userRole changes it); nothing was added, so no hook or note.
        $existing = Person2group2roleP2g2rQuery::create()
            ->filterByGroupId((int) $groupID)
            ->filterByPersonId((int) $userID)
            ->findOne();
        if ($existing === null) {
            $requestedRole = $input['RoleID'] ?? $group->getDefaultRole();
            // Zero means "use group default"; resolve it before validating.
            $roleID = filter_var($requestedRole, FILTER_VALIDATE_INT);
            $roleID = $roleID === 0 ? (int) $group->getDefaultRole() : $roleID;
            if (
                $roleID === false || $roleID <= 0
                || ListOptionQuery::create()
                    ->filterById($group->getRoleListId())
                    ->filterByOptionId($roleID)
                    ->count() === 0
            ) {
                return SlimUtils::renderErrorJSON($response, gettext("That role is not one of this group's roles."), [], 400);
            }

            $locked = _renderTeacherRoleConflict($response, VolunteerClassLinkService::findTeacherWriteConflict(
                (int) $groupID,
                null,
                (int) $roleID === 0 ? (int) $group->getDefaultRole() : (int) $roleID
            ));
            if ($locked !== null) {
                return $locked;
            }

            $groupService = new GroupService();
            if ($groupService->addUserToGroup((int) $groupID, (int) $userID, (int) $roleID) === false) {
                return SlimUtils::renderErrorJSON(
                    $response,
                    gettext('Failed to add person to group'),
                    [],
                    500
                );
            }

            $membership = Person2group2roleP2g2rQuery::create()
                ->filterByGroupId((int) $groupID)
                ->filterByPersonId((int) $userID)
                ->findOne();
            if ($membership !== null) {
                HookManager::doAction(Hooks::GROUP_MEMBER_ADDED, $membership, $group, $person);

                $note = new Note();
                $note->setSystemText(Note::ADDED_TO_GROUP, (string) $group->getName());
                $note->setType('group');
                $note->setEntered(AuthenticationManager::getCurrentUser()->getId());
                $note->setPerId($person->getId());
                $note->save();
            }
        }
        $members = Person2group2roleP2g2rQuery::create()
            ->joinWithPerson()
            ->filterByPersonId((int) $userID)
            ->findByGroupId($groupID);
        return SlimUtils::renderJSON($response, $members->toArray());
    })->add(new PersonMiddleware('userID'))->add(GroupMiddleware::class);

    /**
     * @OA\Post(
     *     path="/groups/{groupID}/userRole/{userID}",
     *     summary="Update a group member's role (ManageGroupRole role required)",
     *     tags={"Groups"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="groupID", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="userID", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\RequestBody(required=true,
     *         @OA\JsonContent(@OA\Property(property="roleID", type="integer"))
     *     ),
     *     @OA\Response(response=200, description="Updated membership object"),
     *     @OA\Response(response=400, description="roleID is not one of the group's roles"),
     *     @OA\Response(response=403, description="ManageGroupRole role required"),
     *     @OA\Response(response=404, description="Group or membership not found"),
     *     @OA\Response(response=409, description="The change is to or from Teacher in a Sunday School class whose teachers are managed by a volunteer team (Volunteer v2, D23)")
     * )
     */
    $group->post('/{groupID:[0-9]+}/userRole/{userID:[0-9]+}', function (Request $request, Response $response, array $args): Response {
        $group = $request->getAttribute('group');
        $userID = (int) $args['userID'];
        $roleID = (int) ($request->getParsedBody()['roleID'] ?? 0);
        $membership = Person2group2roleP2g2rQuery::create()->filterByGroupId($group->getId())->filterByPersonId($userID)->findOne();
        if ($membership === null) {
            throw new HttpNotFoundException($request, gettext('Membership not found'));
        }
        $isGroupRole = ListOptionQuery::create()
            ->filterById($group->getRoleListId())
            ->filterByOptionId($roleID)
            ->count() > 0;
        if (!$isGroupRole) {
            return SlimUtils::renderErrorJSON($response, gettext("That role is not one of this group's roles."), [], 400);
        }
        $locked = _renderTeacherRoleConflict(
            $response,
            VolunteerClassLinkService::findTeacherWriteConflict((int) $group->getId(), (int) $membership->getRoleId(), $roleID)
        );
        if ($locked !== null) {
            return $locked;
        }
        $membership->setRoleId($roleID);
        $membership->save();
        return SlimUtils::renderJSON($response, $membership->toArray());
    })->add(GroupMiddleware::class);

    /**
     * @OA\Post(
     *     path="/groups/{groupID}/members/role",
     *     summary="Move several group members to one of the group's roles (ManageGroupRole role required)",
     *     description="Changes every listed member's role in one transaction. Members already in the role are reported as unchanged. Ids that are not members of the group, and teachers whose role a volunteer team manages (Volunteer v2, D23), are skipped.",
     *     tags={"Groups"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="groupID", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\RequestBody(required=true,
     *         @OA\JsonContent(
     *             required={"personIds", "roleID"},
     *             @OA\Property(property="personIds", type="array", @OA\Items(type="integer")),
     *             @OA\Property(property="roleID", type="integer")
     *         )
     *     ),
     *     @OA\Response(response=200, description="Person ids by outcome",
     *         @OA\JsonContent(
     *             @OA\Property(property="changed", type="array", @OA\Items(type="integer")),
     *             @OA\Property(property="unchanged", type="array", @OA\Items(type="integer")),
     *             @OA\Property(property="skipped", type="array", @OA\Items(type="integer"))
     *         )
     *     ),
     *     @OA\Response(response=400, description="No person ids, or roleID is not one of the group's roles"),
     *     @OA\Response(response=403, description="ManageGroupRole role required"),
     *     @OA\Response(response=404, description="Group not found"),
     *     @OA\Response(response=409, description="roleID is the Teacher role of a Sunday School class whose teachers are managed by a volunteer team (Volunteer v2, D23)")
     * )
     */
    $group->post('/{groupID:[0-9]+}/members/role', function (Request $request, Response $response, array $args): Response {
        $group = $request->getAttribute('group');
        $groupId = (int) $group->getId();
        $body = $request->getParsedBody() ?? [];
        $rawRoleId = $body['roleID'] ?? null;
        $rawPersonIds = $body['personIds'] ?? null;
        // Reject anything that is not a plain integer, so (int) never turns an array into 1.
        $isWholeNumber = fn (mixed $value): bool => is_int($value) || (is_string($value) && ctype_digit($value));
        if (!is_array($rawPersonIds) || !$isWholeNumber($rawRoleId) || array_filter($rawPersonIds, fn (mixed $id): bool => !$isWholeNumber($id)) !== []) {
            return SlimUtils::renderErrorJSON($response, gettext('Invalid request.'), [], 400);
        }
        $roleID = (int) $rawRoleId;
        $personIds = array_values(array_unique(array_filter(
            array_map(intval(...), $rawPersonIds),
            fn (int $id): bool => $id > 0
        )));
        if ($personIds === []) {
            return SlimUtils::renderErrorJSON($response, gettext('Select at least one member.'), [], 400);
        }
        $locked = _renderTeacherRoleConflict(
            $response,
            VolunteerClassLinkService::findTeacherWriteConflict($groupId, null, $roleID)
        );
        if ($locked !== null) {
            return $locked;
        }

        $changed = [];
        $unchanged = [];
        // The teacher lock depends only on the role a member leaves, so it is looked up once per role.
        $lockedFromRole = [];
        $con = Propel::getWriteConnection(PersonTableMap::DATABASE_NAME);
        $con->beginTransaction();
        try {
            // Same group lock deleteGroupRole takes, so the role cannot be deleted between this check and the updates.
            GroupQuery::create()->filterById($groupId)->lockForUpdate()->findOne($con);
            $isGroupRole = ListOptionQuery::create()
                ->filterById($group->getRoleListId())
                ->filterByOptionId($roleID)
                ->count($con) > 0;
            if (!$isGroupRole) {
                $con->rollBack();

                return SlimUtils::renderErrorJSON($response, gettext("That role is not one of this group's roles."), [], 400);
            }
            $memberships = Person2group2roleP2g2rQuery::create()
                ->filterByGroupId($groupId)
                ->filterByPersonId($personIds, Criteria::IN)
                ->find($con);
            foreach ($memberships as $membership) {
                $personId = (int) $membership->getPersonId();
                $fromRoleId = (int) $membership->getRoleId();
                if ($fromRoleId === $roleID) {
                    $unchanged[] = $personId;
                    continue;
                }
                $lockedFromRole[$fromRoleId] ??= VolunteerClassLinkService::findTeacherWriteConflict($groupId, $fromRoleId, $roleID) !== null;
                if ($lockedFromRole[$fromRoleId]) {
                    continue;
                }
                $membership->setRoleId($roleID);
                $membership->save($con);
                $changed[] = $personId;
            }
            $con->commit();
        } catch (\Throwable $e) {
            $con->rollBack();

            return SlimUtils::renderErrorJSON($response, gettext('Failed to update role. Please try again.'), [], 500, $e, $request);
        }

        return SlimUtils::renderJSON($response, [
            'changed'   => $changed,
            'unchanged' => $unchanged,
            'skipped'   => array_values(array_diff($personIds, $changed, $unchanged)),
        ]);
    })->add(GroupMiddleware::class);

    /**
     * @OA\Post(
     *     path="/groups/{groupID}/roles/{roleID}",
     *     summary="Update a group role name or sort order (ManageGroupRole role required)",
     *     tags={"Groups"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="groupID", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="roleID", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\RequestBody(required=true,
     *         @OA\JsonContent(
     *             @OA\Property(property="groupRoleName", type="string", description="New role name"),
     *             @OA\Property(property="groupRoleOrder", type="integer", description="New sort order")
     *         )
     *     ),
     *     @OA\Response(response=200, description="Role updated successfully"),
     *     @OA\Response(response=403, description="ManageGroupRole role required"),
     *     @OA\Response(response=404, description="Group role not found"),
     *     @OA\Response(response=409, description="Renaming the Teacher role of a Sunday School class whose teachers are managed by a volunteer team (Volunteer v2, D23)"),
     *     @OA\Response(response=500, description="Failed to update role")
     * )
     */
    $group->post('/{groupID:[0-9]+}/roles/{roleID:[0-9]+}', function (Request $request, Response $response, array $args): Response {
        try {
            $roleID = (int) $args['roleID'];
            $input = $request->getParsedBody();
            $group = $request->getAttribute('group');
            if (isset($input['groupRoleName'])) {
                $locked = _renderTeacherRoleConflict(
                    $response,
                    VolunteerClassLinkService::findTeacherRoleLock((int) $group->getId(), $roleID)
                );
                if ($locked !== null) {
                    return $locked;
                }
                $groupRole = ListOptionQuery::create()->filterById($group->getRoleListId())->filterByOptionId($roleID)->findOne();
                if ($groupRole === null) {
                    throw new HttpNotFoundException($request, gettext('Group role not found'));
                }
                $groupRole->setOptionName($input['groupRoleName']);
                $groupRole->save();

                return SlimUtils::renderJSON($response, $groupRole->toArray());
            } elseif (isset($input['groupRoleOrder'])) {
                $groupRole = ListOptionQuery::create()->filterById($group->getRoleListId())->filterByOptionId($roleID)->findOne();
                if ($groupRole === null) {
                    throw new HttpNotFoundException($request, gettext('Group role not found'));
                }
                $groupRole->setOptionSequence($input['groupRoleOrder']);
                $groupRole->save();

                return SlimUtils::renderSuccessJSON($response);
            }
            throw new \Exception(gettext('invalid group request'));
        } catch (\Throwable $e) {
            $status = $e->getCode() >= 400 && $e->getCode() < 600 ? $e->getCode() : 500;
            return SlimUtils::renderErrorJSON($response, gettext('Failed to update role. Please try again.'), [], $status, $e, $request);
        }
    })->add(GroupMiddleware::class)
      ->add(new InputSanitizationMiddleware(['groupRoleName' => 'text']));

    /**
     * @OA\Delete(
     *     path="/groups/{groupID}/roles/{roleID}",
     *     summary="Delete a group role (ManageGroupRole role required)",
     *     tags={"Groups"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="groupID", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="roleID", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Role deleted; returns the remaining roles. Members who had it move to the default role (the first remaining role if it was the default)"),
     *     @OA\Response(response=400, description="The group's only role cannot be deleted"),
     *     @OA\Response(response=403, description="ManageGroupRole role required"),
     *     @OA\Response(response=404, description="Group or role not found"),
     *     @OA\Response(response=409, description="Deleting the Teacher role of a Sunday School class whose teachers are managed by a volunteer team (Volunteer v2, D23)"),
     *     @OA\Response(response=500, description="Failed to delete role")
     * )
     */
    $group->delete('/{groupID:[0-9]+}/roles/{roleID:[0-9]+}', function (Request $request, Response $response, array $args): Response {
        try {
            $groupID = (int) $args['groupID'];
            $roleID = (int) $args['roleID'];
            $locked = _renderTeacherRoleConflict(
                $response,
                VolunteerClassLinkService::findTeacherRoleLock($groupID, $roleID)
            );
            if ($locked !== null) {
                return $locked;
            }
            $groupService = new GroupService();

            return SlimUtils::renderJSON($response, $groupService->deleteGroupRole($groupID, $roleID));
        } catch (\Throwable $e) {
            $status = $e->getCode() >= 400 && $e->getCode() < 600 ? $e->getCode() : 500;
            return SlimUtils::renderErrorJSON($response, gettext('Failed to delete role. Please try again.'), [], $status, $e, $request);
        }
    });

    /**
     * @OA\Post(
     *     path="/groups/{groupID}/roles",
     *     summary="Add a new role to a group (ManageGroupRole role required)",
     *     tags={"Groups"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="groupID", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\RequestBody(required=true,
     *         @OA\JsonContent(@OA\Property(property="roleName", type="string"))
     *     ),
     *     @OA\Response(response=200, description="New role created"),
     *     @OA\Response(response=403, description="ManageGroupRole role required"),
     *     @OA\Response(response=500, description="Failed to add role")
     * )
     */
    $group->post('/{groupID:[0-9]+}/roles', function (Request $request, Response $response, array $args): Response {
        try {
            $groupID = $args['groupID'];
            $roleName = $request->getParsedBody()['roleName'];
            $groupService = new GroupService();

            return SlimUtils::renderJSON($response, $groupService->addGroupRole($groupID, $roleName));
        } catch (\Throwable $e) {
            $status = $e->getCode() >= 400 && $e->getCode() < 600 ? $e->getCode() : 500;
            return SlimUtils::renderErrorJSON($response, gettext('Failed to add role. Please try again.'), [], $status, $e, $request);
        }
    })->add(GroupMiddleware::class)
      ->add(new InputSanitizationMiddleware(['roleName' => 'text']));

    /**
     * @OA\Post(
     *     path="/groups/{groupID}/defaultRole",
     *     summary="Set the default role for a group (ManageGroupRole role required)",
     *     tags={"Groups"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="groupID", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\RequestBody(required=true,
     *         @OA\JsonContent(@OA\Property(property="roleID", type="integer"))
     *     ),
     *     @OA\Response(response=200, description="Default role updated"),
     *     @OA\Response(response=400, description="Role does not belong to this group"),
     *     @OA\Response(response=403, description="ManageGroupRole role required")
     * )
     */
    $group->post('/{groupID:[0-9]+}/defaultRole', function (Request $request, Response $response, array $args): Response {
        $input = $request->getParsedBody() ?? [];
        $rawRole = $input['roleID'] ?? null;
        $roleID = filter_var($rawRole, FILTER_VALIDATE_INT);
        $group = $request->getAttribute('group');
        if (
            $roleID === false || $roleID <= 0
            || ListOptionQuery::create()
                ->filterById($group->getRoleListId())
                ->filterByOptionId($roleID)
                ->count() === 0
        ) {
            return SlimUtils::renderErrorJSON($response, gettext("That role is not one of this group's roles."), [], 400);
        }
        $group->setDefaultRole($roleID);
        $group->save();
        return SlimUtils::renderSuccessJSON($response);
    })->add(GroupMiddleware::class);

    /**
     * @OA\Post(
     *     path="/groups/{groupID}/setGroupSpecificPropertyStatus",
     *     summary="Enable or disable group-specific properties (ManageGroupRole role required)",
     *     tags={"Groups"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="groupID", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\RequestBody(required=true,
     *         @OA\JsonContent(@OA\Property(property="GroupSpecificPropertyStatus", type="boolean"))
     *     ),
     *     @OA\Response(response=200, description="Property status updated",
     *         @OA\JsonContent(@OA\Property(property="status", type="string"))
     *     ),
     *     @OA\Response(response=403, description="ManageGroupRole role required"),
     *     @OA\Response(response=500, description="Failed to update properties")
     * )
     */
    $group->post('/{groupID:[0-9]+}/setGroupSpecificPropertyStatus', function (Request $request, Response $response, array $args): Response {
        try {
            $groupID = $args['groupID'];
            $input = $request->getParsedBody();
            $groupService = new GroupService();

            if ($input['GroupSpecificPropertyStatus']) {
                $groupService->enableGroupSpecificProperties($groupID);
                return SlimUtils::renderJSON($response, ['status' => 'group specific properties enabled']);
            } else {
                $groupService->disableGroupSpecificProperties($groupID);
                return SlimUtils::renderJSON($response, ['status' => 'group specific properties disabled']);
            }
        } catch (\Throwable $e) {
            $status = $e->getCode() >= 400 && $e->getCode() < 600 ? $e->getCode() : 500;
            return SlimUtils::renderErrorJSON($response, gettext('Failed to update properties. Please try again.'), [], $status, $e, $request);
        }
    });

    /**
     * @OA\Post(
     *     path="/groups/{groupID}/settings/active/{value}",
     *     summary="Set a group's active status (ManageGroupRole role required)",
     *     tags={"Groups"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="groupID", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="value", in="path", required=true, @OA\Schema(type="string", enum={"true","false"})),
     *     @OA\Response(response=200, description="Active status updated"),
     *     @OA\Response(response=403, description="ManageGroupRole role required")
     * )
     */
    $group->post('/{groupID:[0-9]+}/settings/active/{value}', function (Request $request, Response $response, array $args): Response {
        $flag = $args['value'];
        if ($flag === 'true' || $flag === 'false') {
            $group = $request->getAttribute('group');
            $group->setActive(filter_var($flag, FILTER_VALIDATE_BOOLEAN));
            $group->save();
            return SlimUtils::renderSuccessJSON($response);
        } else {
            throw new \Exception(gettext('Invalid status value'));
        }
    })->add(GroupMiddleware::class);

    /**
     * @OA\Post(
     *     path="/groups/{groupID}/settings/email/export/{value}",
     *     summary="Set the email export flag for a group (ManageGroupRole role required)",
     *     tags={"Groups"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="groupID", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="value", in="path", required=true, @OA\Schema(type="string", enum={"true","false"})),
     *     @OA\Response(response=200, description="Email export flag updated"),
     *     @OA\Response(response=403, description="ManageGroupRole role required")
     * )
     */
    $group->post('/{groupID:[0-9]+}/settings/email/export/{value}', function (Request $request, Response $response, array $args): Response {
        $flag = $args['value'];
        if ($flag === 'true' || $flag === 'false') {
            $group = $request->getAttribute('group');
            $group->setIncludeInEmailExport(filter_var($flag, FILTER_VALIDATE_BOOLEAN));
            $group->save();
            return SlimUtils::renderSuccessJSON($response);
        } else {
            throw new \Exception(gettext('invalid export value'));
        }
    })->add(GroupMiddleware::class);
})->add(ManageGroupOrSundaySchoolRoleAuthMiddleware::class);
