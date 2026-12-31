<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\Authorization\PeopleSettingsAccess;
use ChurchCRM\model\ChurchCRM\GroupQuery;
use ChurchCRM\model\ChurchCRM\ListOption;
use ChurchCRM\model\ChurchCRM\ListOptionQuery;
use ChurchCRM\Service\ClassificationService;
use ChurchCRM\Service\GradeService;
use ChurchCRM\Service\GroupService;
use ChurchCRM\Slim\Middleware\InputSanitizationMiddleware;
use ChurchCRM\Slim\SlimUtils;
use ChurchCRM\Volunteer\Service\VolunteerClassLinkService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpBadRequestException;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpNotFoundException;
use Slim\Routing\RouteCollectorProxy;

/**
 * The option list writes serve every list, and administrators keep all of them. A login that is
 * not an administrator reaches a group's role list with groups.roles.manage, and the people lists
 * (classifications, family roles, person and family custom drop-downs) with people.settings.manage.
 */
$requireOptionListWrite = function (Request $request, int $listId): void {
    $user = AuthenticationManager::getCurrentUser();
    if ($user->isAdmin()) {
        return;
    }
    if ($user->canManageGroupRoles() && GroupQuery::create()->findOneByRoleListId($listId) !== null) {
        return;
    }
    if ($user->canManagePeopleSettings() && PeopleSettingsAccess::isPeopleList($listId)) {
        return;
    }

    throw new HttpForbiddenException($request, gettext('Access Denied'));
};

/** The Teacher role of a linked Sunday School class is managed by its volunteer team (D23). */
$teacherRoleConflict = function (Response $response, int $listId, int $optionId): ?Response {
    $roleGroup = GroupQuery::create()->findOneByRoleListId($listId);
    $locked = $roleGroup === null ? null : VolunteerClassLinkService::findTeacherRoleLock((int) $roleGroup->getId(), $optionId);

    return $locked === null ? null : SlimUtils::renderErrorJSON($response, $locked->getMessage(), $locked->getExtra(), 409);
};

$app->group('/api/options', function (RouteCollectorProxy $group) use ($requireOptionListWrite, $teacherRoleConflict): void {
    // Get all options for a list
    $group->get('/{listId:[0-9]+}', function (Request $request, Response $response, array $args): Response {
        $listId = (int) $args['listId'];
        $options = ListOptionQuery::create()
            ->filterById($listId)
            ->orderByOptionSequence()
            ->find();

        $result = [];
        foreach ($options as $option) {
            $result[] = [
                'optionId' => $option->getOptionId(),
                'optionName' => $option->getOptionName(),
                'optionSequence' => $option->getOptionSequence(),
            ];
        }

        return SlimUtils::renderJSON($response, $result);
    });

    // Add a new option to a list
    $group->post('/{listId:[0-9]+}', function (Request $request, Response $response, array $args) use ($requireOptionListWrite): Response {
        $listId = (int) $args['listId'];
        $requireOptionListWrite($request, $listId);
        $input = (array) $request->getParsedBody();

        $name = (string) ($input['name'] ?? '');
        if (empty($name)) {
            throw new HttpBadRequestException($request, gettext('Option name is required'));
        }

        // Check for duplicate
        $existing = ListOptionQuery::create()
            ->filterById($listId)
            ->filterByOptionName($name)
            ->findOne();
        if ($existing !== null) {
            throw new HttpBadRequestException($request, gettext('An option with that name already exists'));
        }

        // Get next sequence and option ID
        $maxSeq = ListOptionQuery::create()->filterById($listId)->count();
        $maxOptionId = ListOptionQuery::create()
            ->filterById($listId)
            ->orderByOptionId(\Propel\Runtime\ActiveQuery\Criteria::DESC)
            ->findOne();
        $newOptionId = $maxOptionId ? $maxOptionId->getOptionId() + 1 : 1;
        if ($listId === GradeService::listId()) {
            $newOptionId = max($newOptionId, GradeService::FIRST_CUSTOM_OPTION_ID);
        }

        $option = new ListOption();
        $option
            ->setId($listId)
            ->setOptionId($newOptionId)
            ->setOptionName($name)
            ->setOptionSequence($maxSeq + 1);
        $option->save();

        return SlimUtils::renderJSON($response, [
            'optionId' => $option->getOptionId(),
            'optionName' => $option->getOptionName(),
            'optionSequence' => $option->getOptionSequence(),
        ]);
    })->add(new InputSanitizationMiddleware(['name' => 'text']));

    // Update option name
    $group->patch('/{listId:[0-9]+}/{optionId:[0-9]+}', function (Request $request, Response $response, array $args) use ($requireOptionListWrite, $teacherRoleConflict): Response {
        $listId = (int) $args['listId'];
        $optionId = (int) $args['optionId'];
        $requireOptionListWrite($request, $listId);
        $input = (array) $request->getParsedBody();

        if (isset($input['name']) && ($locked = $teacherRoleConflict($response, $listId, $optionId)) !== null) {
            return $locked;
        }

        $option = ListOptionQuery::create()
            ->filterById($listId)
            ->filterByOptionId($optionId)
            ->findOne();
        if ($option === null) {
            throw new HttpNotFoundException($request, gettext('Option not found'));
        }

        if (isset($input['name'])) {
            $name = (string) $input['name'];
            if (empty($name)) {
                throw new HttpBadRequestException($request, gettext('Option name is required'));
            }
            // Check for duplicate
            $duplicate = ListOptionQuery::create()
                ->filterById($listId)
                ->filterByOptionName($name)
                ->filterByOptionId($optionId, \Propel\Runtime\ActiveQuery\Criteria::NOT_EQUAL)
                ->findOne();
            if ($duplicate !== null) {
                throw new HttpBadRequestException($request, gettext('An option with that name already exists'));
            }
            $option->setOptionName($name);
        }

        $option->save();

        return SlimUtils::renderJSON($response, [
            'optionId' => $option->getOptionId(),
            'optionName' => $option->getOptionName(),
            'optionSequence' => $option->getOptionSequence(),
        ]);
    })->add(new InputSanitizationMiddleware(['name' => 'text']));

    // Delete an option
    $group->delete('/{listId:[0-9]+}/{optionId:[0-9]+}', function (Request $request, Response $response, array $args) use ($requireOptionListWrite, $teacherRoleConflict): Response {
        $listId = (int) $args['listId'];
        $optionId = (int) $args['optionId'];
        $requireOptionListWrite($request, $listId);

        if (($locked = $teacherRoleConflict($response, $listId, $optionId)) !== null) {
            return $locked;
        }

        // Don't delete the last option
        $count = ListOptionQuery::create()->filterById($listId)->count();
        if ($count <= 1) {
            throw new HttpBadRequestException($request, gettext('Cannot delete the only remaining option'));
        }

        $option = ListOptionQuery::create()
            ->filterById($listId)
            ->filterByOptionId($optionId)
            ->findOne();
        if ($option === null) {
            throw new HttpNotFoundException($request, gettext('Option not found'));
        }

        $roleGroup = GroupQuery::create()->findOneByRoleListId($listId);
        if ($roleGroup !== null) {
            // Deleting a role moves its members to the role that is the default afterwards. On a linked
            // Sunday School class that must not move anyone into the managed Teacher role (D23).
            $remainingRoles = ListOptionQuery::create()
                ->filterById($listId)
                ->filterByOptionId($optionId, \Propel\Runtime\ActiveQuery\Criteria::NOT_EQUAL)
                ->orderByOptionSequence()
                ->find();
            if ($remainingRoles->count() > 0) {
                $replacementRole = (int) $roleGroup->getDefaultRole() === $optionId
                    ? (int) $remainingRoles->getFirst()->getOptionId()
                    : (int) $roleGroup->getDefaultRole();
                $conflict = VolunteerClassLinkService::findTeacherWriteConflict((int) $roleGroup->getId(), $optionId, $replacementRole);
                if ($conflict !== null) {
                    return SlimUtils::renderErrorJSON($response, $conflict->getMessage(), $conflict->getExtra(), 409);
                }
            }

            try {
                (new GroupService())->deleteGroupRoleFromEditor((int) $roleGroup->getId(), $optionId);
            } catch (\InvalidArgumentException $e) {
                if ($e->getCode() === 404) {
                    throw new HttpNotFoundException($request, gettext('Option not found'));
                }
                throw new HttpBadRequestException($request, gettext('Cannot delete the only remaining option'));
            }

            return SlimUtils::renderSuccessJSON($response);
        }

        $deletedSeq = $option->getOptionSequence();
        $option->delete();

        if ($listId === 1) {
            (new ClassificationService())->removeFromFlags($optionId);
        }

        // Resequence remaining options
        $remaining = ListOptionQuery::create()
            ->filterById($listId)
            ->filterByOptionSequence($deletedSeq, \Propel\Runtime\ActiveQuery\Criteria::GREATER_THAN)
            ->orderByOptionSequence()
            ->find();
        foreach ($remaining as $opt) {
            $opt->setOptionSequence($opt->getOptionSequence() - 1);
            $opt->save();
        }

        // Derive cleanup from listId server-side — never trust client-supplied mode for this.
        switch ($listId) {
            case 1:
                // Person classifications
                \ChurchCRM\model\ChurchCRM\PersonQuery::create()
                    ->filterByClsId($optionId)
                    ->update(['ClsId' => 0]);
                break;
            case 2:
                // Family roles
                \ChurchCRM\model\ChurchCRM\PersonQuery::create()
                    ->filterByFmrId($optionId)
                    ->update(['FmrId' => 0]);
                break;
            case 3:
                // Group types
                GroupQuery::create()
                    ->filterByType($optionId)
                    ->update(['Type' => 0]);
                break;
        }
        if ($listId === GradeService::listId()) {
            \ChurchCRM\model\ChurchCRM\PersonQuery::create()
                ->filterByGradeId($optionId)
                ->update(['GradeId' => null]);
        }

        return SlimUtils::renderSuccessJSON($response);
    });

    // Move option up/down
    $group->post('/{listId:[0-9]+}/{optionId:[0-9]+}/reorder', function (Request $request, Response $response, array $args) use ($requireOptionListWrite): Response {
        $listId = (int) $args['listId'];
        $optionId = (int) $args['optionId'];
        $input = (array) $request->getParsedBody();
        $requireOptionListWrite($request, $listId);
        $direction = $input['direction'] ?? '';

        if ($direction !== 'up' && $direction !== 'down') {
            throw new HttpBadRequestException($request, gettext("Direction must be 'up' or 'down'."));
        }

        $option = ListOptionQuery::create()
            ->filterById($listId)
            ->filterByOptionId($optionId)
            ->findOne();
        if ($option === null) {
            throw new HttpNotFoundException($request, gettext('Option not found'));
        }

        $currentSeq = $option->getOptionSequence();
        $swapSeq = $direction === 'up' ? $currentSeq - 1 : $currentSeq + 1;

        $swapOption = ListOptionQuery::create()
            ->filterById($listId)
            ->filterByOptionSequence($swapSeq)
            ->findOne();
        if ($swapOption === null) {
            // Already at top/bottom
            return SlimUtils::renderSuccessJSON($response);
        }

        // Swap sequences
        $option->setOptionSequence($swapSeq);
        $swapOption->setOptionSequence($currentSeq);
        $option->save();
        $swapOption->save();

        return SlimUtils::renderSuccessJSON($response);
    });

    // Set default role (grproles mode only)
    $group->post('/{listId:[0-9]+}/{optionId:[0-9]+}/default', function (Request $request, Response $response, array $args) use ($requireOptionListWrite): Response {
        $listId = (int) $args['listId'];
        $optionId = (int) $args['optionId'];

        $requireOptionListWrite($request, $listId);
        $group = GroupQuery::create()->findOneByRoleListId($listId);
        if ($group === null) {
            throw new HttpNotFoundException($request, gettext('Group not found for this role list'));
        }
        if (ListOptionQuery::create()->filterById($listId)->filterByOptionId($optionId)->count() === 0) {
            throw new HttpBadRequestException($request, gettext("That role is not one of this group's roles."));
        }

        $group->setDefaultRole($optionId);
        $group->save();

        return SlimUtils::renderSuccessJSON($response);
    });

    // Toggle a classification in/out of a comma-separated ID setting (classifications list only — listId 1)
    $toggleClassificationFlag = fn (string $toggleMethod, string $responseKey, string $wrongListMessage): \Closure =>
        function (Request $request, Response $response, array $args) use ($toggleMethod, $responseKey, $wrongListMessage, $requireOptionListWrite): Response {
            $listId = (int) $args['listId'];
            $optionId = (int) $args['optionId'];

            $requireOptionListWrite($request, $listId);

            if ($listId !== 1) {
                throw new HttpBadRequestException($request, $wrongListMessage);
            }

            $option = ListOptionQuery::create()
                ->filterById($listId)
                ->filterByOptionId($optionId)
                ->findOne();
            if ($option === null) {
                throw new HttpNotFoundException($request, gettext('Option not found'));
            }

            $ids = (new ClassificationService())->$toggleMethod($optionId);

            return SlimUtils::renderJSON($response, [$responseKey => $ids]);
        };

    $group->post('/{listId:[0-9]+}/{optionId:[0-9]+}/inactive', $toggleClassificationFlag(
        'toggleInactive',
        'inactive',
        gettext('Inactive status can only be toggled for the classifications list'),
    ));
    $group->post('/{listId:[0-9]+}/{optionId:[0-9]+}/directory', $toggleClassificationFlag(
        'toggleDirectory',
        'directory',
        gettext('Directory inclusion can only be toggled for the classifications list'),
    ));
});
