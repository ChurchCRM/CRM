<?php

namespace ChurchCRM\Service;

use ChurchCRM\Exceptions\CreateRefusedException;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\Group;
use ChurchCRM\model\ChurchCRM\GroupQuery;
use ChurchCRM\model\ChurchCRM\ListOptionQuery;
use ChurchCRM\model\ChurchCRM\Map\PersonTableMap;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonCustom;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\model\ChurchCRM\VolunteerTeamQuery;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\EmailAddress;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\Utils\LoggerUtils;
use ChurchCRM\Volunteer\Service\VolunteerClassLinkService;
use ChurchCRM\Volunteer\VolunteerException;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;

/**
 * Creates a person with their family link, classification, group memberships and custom
 * field values in one transaction. The person fields and their save are shared with
 * {@see FamilyCreateService}, which creates several people at once.
 *
 * Input is the Add Person wizard's JSON shape:
 *   person:       firstName, middleName, lastName, suffix, gender, birthDate (ISO), hideAge, email,
 *                 cellPhone, homePhone, familyId, roleId, classificationId, gradeId,
 *                 groups: [{groupId, roleId, roleName}]
 *   customFields: {c1: value, ...}
 */
final class PersonCreateService
{
    public const int FAMILY_ROLE_LIST = 2;
    public const int CLASSIFICATION_LIST = 1;

    /**
     * The active groups and roles the Add Person and Add Family wizards offer. A class linked
     * to a Ministries team leaves out Teacher, which a membership write there would refuse.
     *
     * @return list<array{id: int, name: string, defaultRoleId: int, roles: list<array{id: int, name: string}>}>
     */
    public static function wizardGroups(): array
    {
        $linkedClassIds = array_map(intval(...), VolunteerTeamQuery::create()
            ->filterByClassGroupId(null, Criteria::ISNOTNULL)
            ->select(['ClassGroupId'])
            ->find()
            ->getData());

        $groups = [];
        foreach (GroupQuery::create()->filterByActive(true)->orderByName()->find() as $group) {
            $lockedRoleId = in_array((int) $group->getId(), $linkedClassIds, true)
                ? VolunteerClassLinkService::teacherRoleId($group)
                : null;
            $roles = [];
            foreach (ListOptionQuery::create()->filterById((int) $group->getRoleListId())->orderByOptionSequence()->find() as $option) {
                if ((int) $option->getOptionId() !== $lockedRoleId) {
                    $roles[] = ['id' => (int) $option->getOptionId(), 'name' => $option->getOptionName()];
                }
            }
            $defaultRoleId = (int) $group->getDefaultRole();
            $groups[] = [
                'id' => (int) $group->getId(),
                'name' => $group->getName(),
                'defaultRoleId' => $defaultRoleId === $lockedRoleId ? ($roles[0]['id'] ?? 0) : $defaultRoleId,
                'roles' => $roles,
            ];
        }

        return $groups;
    }

    /**
     * @return array<string, string> field path => message; empty when create() can save the input
     */
    public function validate(array $input, User $user): array
    {
        return $this->normalize($input, $user)[1];
    }

    /**
     * @throws CreateRefusedException when anything entered cannot be saved as reviewed
     */
    public function create(array $input, User $user): Person
    {
        [$data, $errors] = $this->normalize($input, $user);
        if ($errors !== []) {
            $path = (string) array_key_first($errors);

            throw new CreateRefusedException($path, $errors[$path]);
        }

        $connection = Propel::getWriteConnection(PersonTableMap::DATABASE_NAME);
        $connection->beginTransaction();
        try {
            $familyId = $data['person']['familyId'];
            if ($familyId > 0) {
                PersonDeletionService::lockFamily($familyId, $connection);
                if (!FamilyQuery::create()->filterById($familyId)->exists($connection)) {
                    throw new CreateRefusedException('person.familyId', gettext('That family no longer exists. Choose a family and try again.'));
                }
            }
            $person = $this->savePerson($data['person'], $familyId, 'person.', $user, $connection);
            (new CustomFieldService())->saveCreateValues('person', (int) $person->getId(), $data['customFields']);
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();

            throw $e;
        }

        $this->announceCreated($person);

        return $person;
    }

    /**
     * Checks one new person's fields. Errors go to $errors under $path . field name.
     *
     * @param array<string, mixed> $raw
     * @param array<string, string> $errors
     * @return array<string, mixed>|null null when every identifying field is blank
     */
    public function normalizePerson(array $raw, string $path, string $fallbackLastName, User $user, array &$errors): ?array
    {
        $text = static fn (string $key): string => InputUtils::sanitizeText((string) ($raw[$key] ?? ''));

        $person = [
            'firstName' => $text('firstName'),
            'middleName' => $text('middleName'),
            'lastName' => $text('lastName'),
            'suffix' => $text('suffix'),
            'email' => $text('email'),
            'cellPhone' => $text('cellPhone'),
            'homePhone' => $text('homePhone'),
            'roleId' => (int) ($raw['roleId'] ?? 0),
            'gender' => (int) ($raw['gender'] ?? 0),
            'classificationId' => (int) ($raw['classificationId'] ?? 0),
            'gradeId' => GradeService::resolve($raw['gradeId'] ?? null),
            'hideAge' => !empty($raw['hideAge']),
            'birthDate' => '',
            'groups' => [],
        ];

        if ($person['firstName'] === '') {
            if (implode('', [$person['lastName'], $person['email'], $person['cellPhone'], $person['homePhone'], (string) ($raw['birthDate'] ?? '')]) === '') {
                return null;
            }
            $errors[$path . 'firstName'] = gettext('First name must be entered');
        }
        if ($person['lastName'] === '') {
            $person['lastName'] = $fallbackLastName;
        }
        if (!in_array($person['gender'], [0, 1, 2], true)) {
            $errors[$path . 'gender'] = gettext('Invalid gender');
        }
        if ($person['roleId'] !== 0 && !$this->isListOption(self::FAMILY_ROLE_LIST, $person['roleId'])) {
            $errors[$path . 'roleId'] = gettext('Invalid family role');
        }
        if ($person['classificationId'] !== 0 && !$this->isListOption(self::CLASSIFICATION_LIST, $person['classificationId'])) {
            $errors[$path . 'classificationId'] = gettext('Invalid classification');
        }
        if ($person['email'] !== '' && !EmailAddress::isValid($person['email'])) {
            $errors[$path . 'email'] = EmailAddress::validationMessage();
        }

        $birthDate = trim((string) ($raw['birthDate'] ?? ''));
        if ($birthDate !== '') {
            $person['birthDate'] = DateTimeUtils::parseIsoDate($birthDate);
            if ($person['birthDate'] === '' || $person['birthDate'] > DateTimeUtils::getTodayDate()) {
                $errors[$path . 'birthDate'] = gettext('Invalid Birth Date.');
            }
        }

        $rawGroups = is_array($raw['groups'] ?? null) ? $raw['groups'] : [];
        if ($rawGroups !== [] && !$user->isManageGroupsEnabled()) {
            $errors[$path . 'groups'] = gettext('You do not have permission to manage groups');
            $rawGroups = [];
        }
        $seen = [];
        foreach ($rawGroups as $rawGroup) {
            $groupId = (int) ($rawGroup['groupId'] ?? 0);
            if (isset($seen[$groupId])) {
                continue;
            }
            $seen[$groupId] = true;
            $group = GroupQuery::create()->findPk($groupId);
            if ($group === null) {
                $errors[$path . 'groups'] = gettext('Group not found');
                continue;
            }
            // 0 is the group's default role, read when the membership is saved.
            $roleId = (int) ($rawGroup['roleId'] ?? 0);
            if ($roleId !== 0 && !$this->isListOption((int) $group->getRoleListId(), $roleId)) {
                $errors[$path . 'groups'] = gettext('Invalid group role');
                continue;
            }
            $roleName = $rawGroup['roleName'] ?? null;
            $person['groups'][] = [$group, $roleId, is_string($roleName) ? $roleName : null];
        }

        return $person;
    }

    /**
     * Saves a person checked by {@see normalizePerson()}, with an empty custom field row and
     * the group memberships, on the caller's transaction. Nothing is announced here: the
     * caller passes the person to {@see announceCreated()} after its commit.
     *
     * @param array<string, mixed> $data
     *
     * @throws CreateRefusedException
     */
    public function savePerson(array $data, int $familyId, string $path, User $user, ConnectionInterface $connection): Person
    {
        $person = (new Person())
            ->setFirstName($data['firstName'])
            ->setMiddleName($data['middleName'])
            ->setLastName($data['lastName'])
            ->setSuffix($data['suffix'])
            ->setEmail($data['email'])
            ->setCellPhone($data['cellPhone'])
            ->setHomePhone($data['homePhone'])
            ->setFamId($familyId > 0 ? $familyId : null)
            ->setFmrId($familyId > 0 ? $data['roleId'] : 0)
            ->setGender($data['gender'])
            ->setClsId($data['classificationId'])
            ->setGradeId($data['gradeId'])
            ->setFlags($data['hideAge'] ? 1 : 0)
            ->setDateEntered(new \DateTimeImmutable())
            ->setEnteredBy($user->getId());
        if ($data['birthDate'] !== '') {
            [$year, $month, $day] = array_map(intval(...), explode('-', $data['birthDate']));
            $person->setBirthYear($year)->setBirthMonth($month)->setBirthDay($day);
        }
        $person->holdCreateAnnouncement();
        $person->save($connection);
        (new PersonCustom())->setPerId($person->getId())->save($connection);

        $groupService = new GroupService();
        foreach ($data['groups'] as [$group, $roleId, $roleName]) {
            $roleId = $this->lockGroupRole($group, $roleId, $roleName, $path . 'groups', $connection);
            try {
                $groupService->addMembership($group, (int) $person->getId(), $roleId, $connection);
            } catch (VolunteerException $e) {
                throw new CreateRefusedException($path . 'groups', $e->getMessage());
            }
        }

        return $person;
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array{0: array{person: array<string, mixed>, customFields: array<string, string>}, 1: array<string, string>}
     */
    private function normalize(array $input, User $user): array
    {
        $errors = [];
        $raw = is_array($input['person'] ?? null) ? $input['person'] : [];

        $familyId = (int) ($raw['familyId'] ?? 0);
        $familyName = '';
        if ($familyId > 0) {
            $family = FamilyQuery::create()->findPk($familyId);
            if ($family === null) {
                $errors['person.familyId'] = gettext('That family no longer exists. Choose a family and try again.');
                $familyId = 0;
            } else {
                $familyName = (string) $family->getName();
            }
        }

        $person = $this->normalizePerson($raw, 'person.', $familyName, $user, $errors);
        if ($person === null) {
            $errors['person.firstName'] = gettext('First name must be entered');
            $person = [];
        } elseif ($person['lastName'] === '') {
            $errors['person.lastName'] = gettext('Enter a last name.');
        }
        $person['familyId'] = $familyId;

        $customFields = (new CustomFieldService())->checkCreateValues('person', is_array($input['customFields'] ?? null) ? $input['customFields'] : []);
        foreach ($customFields['errors'] as $fieldId => $message) {
            $errors['customFields.' . $fieldId] = $message;
        }

        return [['person' => $person, 'customFields' => $customFields['values']], $errors];
    }

    /** The people are committed by now, so a mail problem must not report the create as failed. */
    public function announceCreated(Person ...$people): void
    {
        foreach ($people as $person) {
            try {
                $person->announceCreate();
            } catch (\Throwable $e) {
                LoggerUtils::getAppLogger()->warning('New person notification email failed', ['exception' => $e]);
            }
        }
    }

    /**
     * The role to store, read while the group row is locked so deleteGroupRole() cannot run
     * until this transaction ends. A role id is reused after its role is deleted, so the name
     * the user reviewed tells a replacement apart. The reads select columns because a model
     * object would come back from Propel's instance pool.
     */
    private function lockGroupRole(Group $group, int $roleId, ?string $roleName, string $path, ConnectionInterface $connection): int
    {
        $defaultRoleId = GroupQuery::create()->filterById($group->getId())->select(['DefaultRole'])->lockForUpdate()->findOne($connection);
        if ($defaultRoleId === null) {
            throw new CreateRefusedException($path, gettext('Group not found'));
        }
        if ($roleId === 0) {
            return (int) $defaultRoleId;
        }
        $currentName = ListOptionQuery::create()
            ->filterById($group->getRoleListId())
            ->filterByOptionId($roleId)
            ->select(['OptionName'])
            ->lockForUpdate()
            ->findOne($connection);
        if ($currentName === null || ($roleName !== null && $roleName !== $currentName)) {
            throw new CreateRefusedException($path, gettext('The group role you chose has changed. Reload the page and choose it again.'));
        }

        return $roleId;
    }

    private function isListOption(int $listId, int $optionId): bool
    {
        return ListOptionQuery::create()->filterById($listId)->filterByOptionId($optionId)->count() > 0;
    }
}
