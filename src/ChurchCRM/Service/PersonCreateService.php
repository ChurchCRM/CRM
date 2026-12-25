<?php

namespace ChurchCRM\Service;

use ChurchCRM\Emails\notifications\NewPersonOrFamilyEmail;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\GroupQuery;
use ChurchCRM\model\ChurchCRM\ListOptionQuery;
use ChurchCRM\model\ChurchCRM\Map\PersonTableMap;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonCustom;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\EmailAddress;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\Utils\LoggerUtils;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;

/**
 * Creates a person with their family link, classification, group memberships and custom
 * field values in one transaction. The person fields and their save are shared with
 * {@see FamilyCreateService}, which creates several people at once.
 *
 * Input is the Add Person wizard's JSON shape:
 *   person:       firstName, middleName, lastName, suffix, gender, birthDate (ISO), hideAge, email,
 *                 cellPhone, homePhone, familyId, roleId, classificationId, gradeId, groups: [{groupId, roleId}]
 *   customFields: {c1: value, ...}
 */
final class PersonCreateService
{
    public const FAMILY_ROLE_LIST = 2;
    public const CLASSIFICATION_LIST = 1;

    /**
     * @return array<string, string> field path => message; empty when create() can save the input
     */
    public function validate(array $input, User $user): array
    {
        return $this->normalize($input, $user)[1];
    }

    /**
     * @throws \InvalidArgumentException when validate() reports errors for the input, or the family is gone
     */
    public function create(array $input, User $user): Person
    {
        [$data, $errors] = $this->normalize($input, $user);
        if ($errors !== []) {
            throw new \InvalidArgumentException(implode(' ', $errors));
        }

        $connection = Propel::getWriteConnection(PersonTableMap::DATABASE_NAME);
        $connection->beginTransaction();
        try {
            $familyId = $data['person']['familyId'];
            if ($familyId > 0) {
                PersonDeletionService::lockFamily($familyId, $connection);
                if (!FamilyQuery::create()->filterById($familyId)->exists($connection)) {
                    throw new \InvalidArgumentException(gettext('That family no longer exists. Choose a family and try again.'));
                }
            }
            $person = $this->savePerson($data['person'], $familyId, $user, $connection);
            (new CustomFieldService())->savePersonValues((int) $person->getId(), $data['customFields']);
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();

            throw $e;
        }

        if ($familyId === 0) {
            $this->sendNewPersonEmail($person);
        }

        return $person;
    }

    /**
     * Checks one new person's fields. Errors go to $errors under $path . field name.
     *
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
            $roleId = (int) ($rawGroup['roleId'] ?? 0);
            if ($roleId === 0) {
                $roleId = (int) $group->getDefaultRole();
            } elseif (!$this->isListOption((int) $group->getRoleListId(), $roleId)) {
                $errors[$path . 'groups'] = gettext('Invalid group role');
                continue;
            }
            $person['groups'][] = [$group, $roleId];
        }

        return $person;
    }

    /**
     * Saves a person checked by {@see normalizePerson()}, with an empty custom field row and
     * the group memberships, on the caller's transaction. No new-person email is sent here:
     * a caller saving a person with no family sends it after its commit.
     *
     * @param array<string, mixed> $data
     */
    public function savePerson(array $data, int $familyId, User $user, ConnectionInterface $connection): Person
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
            [$year, $month, $day] = array_map('intval', explode('-', $data['birthDate']));
            $person->setBirthYear($year)->setBirthMonth($month)->setBirthDay($day);
        }
        $person->holdNewPersonEmail();
        $person->save($connection);
        (new PersonCustom())->setPerId($person->getId())->save($connection);

        $groupService = new GroupService();
        foreach ($data['groups'] as [$group, $roleId]) {
            $groupService->addMembership($group, (int) $person->getId(), $roleId, $connection);
        }

        return $person;
    }

    /**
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

    /** The person is committed by now, so a mail problem must not report the create as failed. */
    private function sendNewPersonEmail(Person $person): void
    {
        try {
            NewPersonOrFamilyEmail::sendIfConfigured($person);
        } catch (\Throwable $e) {
            LoggerUtils::getAppLogger()->warning('New Person Notification Email Error: ' . $e->getMessage());
        }
    }

    private function isListOption(int $listId, int $optionId): bool
    {
        return ListOptionQuery::create()->filterById($listId)->filterByOptionId($optionId)->count() > 0;
    }
}
