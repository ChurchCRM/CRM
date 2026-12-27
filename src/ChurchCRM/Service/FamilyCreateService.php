<?php

namespace ChurchCRM\Service;

use ChurchCRM\dto\Cart;
use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\model\ChurchCRM\GroupQuery;
use ChurchCRM\model\ChurchCRM\ListOptionQuery;
use ChurchCRM\model\ChurchCRM\Map\FamilyTableMap;
use ChurchCRM\model\ChurchCRM\Note;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonCustom;
use ChurchCRM\model\ChurchCRM\PropertyQuery;
use ChurchCRM\model\ChurchCRM\RecordProperty;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\Utils\CustomFieldUtils;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\EmailAddress;
use ChurchCRM\Utils\InputUtils;
use Propel\Runtime\Propel;

/**
 * Creates a family, its members and everything else a new household starts with (group
 * memberships, family properties, custom field values, a first note) in one transaction.
 *
 * Input is the wizard's JSON shape:
 *   family:       name, homePhone, weddingDate (ISO), externalId, sendNewsletter, address1, address2,
 *                 city, state, zip, country, secondAddress {address1, address2, city, state, zip, country, isMailing}
 *   members:      [{firstName, middleName, lastName, suffix, roleId, gender, birthDate (ISO), hideAge,
 *                 classificationId, gradeId, email, cellPhone, groups: [{groupId, roleId}]}]
 *   properties:   [{propertyId, value}]
 *   customFields: {c1: value, ...}
 *   note:         {text, private}
 *   addToCart:    bool
 */
final class FamilyCreateService
{
    public const int FAMILY_ROLE_LIST = 2;
    public const int CLASSIFICATION_LIST = 1;

    /** @var array<string, string> field path => message */
    private array $errors = [];

    /**
     * @return array<string, string> field path => message; empty when create() can save the input
     */
    public function validate(array $input, User $user): array
    {
        $this->errors = [];
        $this->normalize($input, $user);

        return $this->errors;
    }

    /**
     * @throws \InvalidArgumentException when validate() reports errors for the input
     */
    public function create(array $input, User $user): Family
    {
        $this->errors = [];
        $data = $this->normalize($input, $user);
        if ($this->errors !== []) {
            throw new \InvalidArgumentException(implode(' ', $this->errors));
        }

        $connection = Propel::getWriteConnection(FamilyTableMap::DATABASE_NAME);
        $connection->beginTransaction();
        try {
            $family = $this->saveFamily($data['family'], $user, $connection);
            $groupService = new GroupService();
            foreach ($data['members'] as $memberData) {
                $person = $this->saveMember($memberData, $family, $user, $connection);
                foreach ($memberData['groups'] as [$group, $roleId]) {
                    $groupService->addMembership($group, (int) $person->getId(), $roleId, $connection);
                }
            }

            foreach ($data['properties'] as [$propertyId, $value]) {
                (new RecordProperty())
                    ->setPropertyId($propertyId)
                    ->setRecordId((int) $family->getId())
                    ->setPropertyValue($value)
                    ->save($connection);
            }

            (new CustomFieldService())->saveFamilyValues((int) $family->getId(), $data['customFields']);

            if ($data['note'] !== null) {
                $note = (new Note())
                    ->setFamId($family->getId())
                    ->setText($data['note']['text'])
                    ->setPrivate($data['note']['private'] ? 1 : 0)
                    ->setType('note');
                $note->setEntered($user->getId());
                $note->save($connection);
            }

            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();

            throw $e;
        }

        if ($family->hasAddress()) {
            (new FamilyService())->autoGeocodeFamily($family);
        }

        if ($data['addToCart']) {
            Cart::addFamily((int) $family->getId());
        }

        return $family;
    }

    /**
     * @param array<string, mixed> $input
     */
    private function normalize(array $input, User $user): array
    {
        $family = $this->normalizeFamily(is_array($input['family'] ?? null) ? $input['family'] : []);

        $members = [];
        $rawMembers = is_array($input['members'] ?? null) ? array_values($input['members']) : [];
        foreach ($rawMembers as $index => $rawMember) {
            $member = $this->normalizeMember(is_array($rawMember) ? $rawMember : [], $index, $family['name'], $user);
            if ($member !== null) {
                $members[] = $member;
            }
        }
        if ($members === []) {
            $this->errors['members'] = gettext('Add at least one family member');
        }

        $note = null;
        $noteText = trim((string) ($input['note']['text'] ?? ''));
        if ($noteText !== '') {
            if (!$user->isNotesEnabled()) {
                $this->errors['note'] = gettext('You do not have permission to add notes');
            }
            $note = ['text' => InputUtils::sanitizeHTML($noteText), 'private' => !empty($input['note']['private'])];
        }

        return [
            'family' => $family,
            'members' => $members,
            'properties' => $this->normalizeProperties(is_array($input['properties'] ?? null) ? $input['properties'] : [], $user),
            'customFields' => $this->normalizeCustomFields(is_array($input['customFields'] ?? null) ? $input['customFields'] : []),
            'note' => $note,
            'addToCart' => !empty($input['addToCart']),
        ];
    }

    /**
     * @param array<string, mixed> $raw
     */
    private function normalizeFamily(array $raw): array
    {
        $text = static fn (string $key, ?array $from = null): string => InputUtils::sanitizeText((string) (($from ?? $raw)[$key] ?? ''));

        $family = [
            'name' => $text('name'),
            'homePhone' => $text('homePhone'),
            'externalId' => $text('externalId'),
            'sendNewsletter' => !array_key_exists('sendNewsletter', $raw) || !empty($raw['sendNewsletter']),
            'address1' => $text('address1'),
            'address2' => $text('address2'),
            'city' => $text('city'),
            'state' => $text('state'),
            'zip' => $text('zip'),
            'country' => $text('country'),
            'weddingDate' => '',
            'second' => null,
        ];

        if ($family['name'] === '') {
            $this->errors['family.name'] = gettext('You must enter a name');
        }
        if (!Family::externalIdFits($family['externalId'])) {
            $this->errors['family.externalId'] = sprintf(
                gettext('External ID can be at most %d characters. This one has %d.'),
                Family::EXTERNAL_ID_MAX_LENGTH,
                mb_strlen($family['externalId'], 'UTF-8')
            );
        }

        $weddingDate = trim((string) ($raw['weddingDate'] ?? ''));
        if ($weddingDate !== '') {
            $family['weddingDate'] = DateTimeUtils::parseIsoDate($weddingDate);
            if ($family['weddingDate'] === '' || $family['weddingDate'] > DateTimeUtils::getTodayDate()) {
                $this->errors['family.weddingDate'] = gettext('Not a valid Wedding Date');
            }
        }

        $second = is_array($raw['secondAddress'] ?? null) ? $raw['secondAddress'] : [];
        $secondAddress = [
            'address1' => $text('address1', $second),
            'address2' => $text('address2', $second),
            'city' => $text('city', $second),
            'state' => $text('state', $second),
            'zip' => $text('zip', $second),
            'country' => $text('country', $second),
            'isMailing' => !empty($second['isMailing']),
        ];
        if ($secondAddress['address1'] !== '' || $secondAddress['city'] !== '') {
            $family['second'] = $secondAddress;
        } elseif ($secondAddress['isMailing']) {
            $this->errors['family.secondAddress'] = gettext('Enter a second address before marking it as the mailing address');
        }

        return $family;
    }

    /**
     * @param array<string, mixed> $raw
     */
    private function normalizeMember(array $raw, int $index, string $familyName, User $user): ?array
    {
        $text = static fn (string $key): string => InputUtils::sanitizeText((string) ($raw[$key] ?? ''));
        $path = 'members.' . $index . '.';

        $member = [
            'firstName' => $text('firstName'),
            'middleName' => $text('middleName'),
            'lastName' => $text('lastName'),
            'suffix' => $text('suffix'),
            'email' => $text('email'),
            'cellPhone' => $text('cellPhone'),
            'roleId' => (int) ($raw['roleId'] ?? 0),
            'gender' => (int) ($raw['gender'] ?? 0),
            'classificationId' => (int) ($raw['classificationId'] ?? 0),
            'gradeId' => GradeService::resolve($raw['gradeId'] ?? null),
            'hideAge' => !empty($raw['hideAge']),
            'birthDate' => '',
            'groups' => [],
        ];

        if ($member['firstName'] === '') {
            if (implode('', [$member['lastName'], $member['email'], $member['cellPhone'], (string) ($raw['birthDate'] ?? '')]) === '') {
                return null;
            }
            $this->errors[$path . 'firstName'] = gettext('First name must be entered');
        }
        if ($member['lastName'] === '') {
            $member['lastName'] = $familyName;
        }
        if (!in_array($member['gender'], [0, 1, 2], true)) {
            $this->errors[$path . 'gender'] = gettext('Invalid gender');
        }
        if ($member['roleId'] !== 0 && !$this->isListOption(self::FAMILY_ROLE_LIST, $member['roleId'])) {
            $this->errors[$path . 'roleId'] = gettext('Invalid family role');
        }
        if ($member['classificationId'] !== 0 && !$this->isListOption(self::CLASSIFICATION_LIST, $member['classificationId'])) {
            $this->errors[$path . 'classificationId'] = gettext('Invalid classification');
        }
        if ($member['email'] !== '' && !EmailAddress::isValid($member['email'])) {
            $this->errors[$path . 'email'] = EmailAddress::validationMessage();
        }

        $birthDate = trim((string) ($raw['birthDate'] ?? ''));
        if ($birthDate !== '') {
            $member['birthDate'] = DateTimeUtils::parseIsoDate($birthDate);
            if ($member['birthDate'] === '' || $member['birthDate'] > DateTimeUtils::getTodayDate()) {
                $this->errors[$path . 'birthDate'] = gettext('Invalid Birth Date.');
            }
        }

        $rawGroups = is_array($raw['groups'] ?? null) ? $raw['groups'] : [];
        if ($rawGroups !== [] && !$user->isManageGroupsEnabled()) {
            $this->errors[$path . 'groups'] = gettext('You do not have permission to manage groups');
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
                $this->errors[$path . 'groups'] = gettext('Group not found');
                continue;
            }
            $roleId = (int) ($rawGroup['roleId'] ?? 0);
            if ($roleId === 0) {
                $roleId = (int) $group->getDefaultRole();
            } elseif (!$this->isListOption((int) $group->getRoleListId(), $roleId)) {
                $this->errors[$path . 'groups'] = gettext('Invalid group role');
                continue;
            }
            $member['groups'][] = [$group, $roleId];
        }

        return $member;
    }

    /**
     * @return list<array{0: int, 1: string}>
     */
    private function normalizeProperties(array $raw, User $user): array
    {
        if ($raw !== [] && !$user->isEditRecordsEnabled()) {
            $this->errors['properties'] = gettext('You do not have permission to assign properties');

            return [];
        }

        $properties = [];
        foreach ($raw as $rawProperty) {
            $propertyId = (int) ($rawProperty['propertyId'] ?? 0);
            if (isset($properties[$propertyId])) {
                continue;
            }
            $property = PropertyQuery::create()->filterByProClass(PropertyService::CLASS_FAMILY)->findOneByProId($propertyId);
            if ($property === null) {
                $this->errors['properties'] = gettext('Property not found');
                continue;
            }
            $value = $property->getProPrompt() !== '' && $property->getProPrompt() !== null
                ? InputUtils::sanitizeText((string) ($rawProperty['value'] ?? ''))
                : '';
            $properties[$propertyId] = [$propertyId, $value];
        }

        return array_values($properties);
    }

    /**
     * @return array<string, string>
     */
    private function normalizeCustomFields(array $raw): array
    {
        $values = [];
        $errors = [];
        foreach ((new CustomFieldService())->getVisibleFamilyFields() as $field) {
            $fieldId = $field->getField();
            if (!array_key_exists($fieldId, $raw)) {
                continue;
            }
            $value = CustomFieldUtils::cleanInput($raw[$fieldId]);
            if ((int) $field->getTypeId() === 2) {
                if ($value !== '' && DateTimeUtils::parseIsoDate($value) === '') {
                    $this->errors['customFields.' . $fieldId] = gettext('Not a valid date');
                    continue;
                }
            } elseif (!CustomFieldUtils::validate($field->getTypeId(), $value, $fieldId, $errors)) {
                $this->errors['customFields.' . $fieldId] = $errors[$fieldId];
                continue;
            }
            $values[$fieldId] = $value;
        }

        return $values;
    }

    private function isListOption(int $listId, int $optionId): bool
    {
        return ListOptionQuery::create()->filterById($listId)->filterByOptionId($optionId)->count() > 0;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function saveFamily(array $data, User $user, $connection): Family
    {
        $second = $data['second'] ?? [];
        $family = (new Family())
            ->setName($data['name'])
            ->setAddress1($data['address1'])
            ->setAddress2($data['address2'])
            ->setCity($data['city'])
            ->setState($data['state'])
            ->setZip($data['zip'])
            ->setCountry($data['country'])
            ->setSecondAddress1($second['address1'] ?? '')
            ->setSecondAddress2($second['address2'] ?? '')
            ->setSecondCity($second['city'] ?? '')
            ->setSecondState($second['state'] ?? '')
            ->setSecondZip($second['zip'] ?? '')
            ->setSecondCountry($second['country'] ?? '')
            ->setSecondIsMailing($second['isMailing'] ?? false)
            ->setHomePhone($data['homePhone'])
            ->setSendNewsletter($data['sendNewsletter'] ? 'TRUE' : 'FALSE')
            ->setWeddingdate($data['weddingDate'] !== '' ? $data['weddingDate'] : null)
            ->setExternalId($data['externalId'] !== '' ? $data['externalId'] : null)
            ->setDateEntered(new \DateTimeImmutable())
            ->setEnteredBy($user->getId());
        $family->save($connection);

        return $family;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function saveMember(array $data, Family $family, User $user, $connection): Person
    {
        $person = (new Person())
            ->setFirstName($data['firstName'])
            ->setMiddleName($data['middleName'])
            ->setLastName($data['lastName'])
            ->setSuffix($data['suffix'])
            ->setEmail($data['email'])
            ->setCellPhone($data['cellPhone'])
            ->setFamId($family->getId())
            ->setFmrId($data['roleId'])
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
        $person->save($connection);
        (new PersonCustom())->setPerId($person->getId())->save($connection);

        return $person;
    }
}
