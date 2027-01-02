<?php

namespace ChurchCRM\Service;

use ChurchCRM\dto\Cart;
use ChurchCRM\Exceptions\CreateRefusedException;
use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\model\ChurchCRM\Map\FamilyTableMap;
use ChurchCRM\model\ChurchCRM\Note;
use ChurchCRM\model\ChurchCRM\PropertyQuery;
use ChurchCRM\model\ChurchCRM\RecordProperty;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\Utils\DateTimeUtils;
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
 *                 classificationId, gradeId, email, cellPhone, groups: [{groupId, roleId, roleName}]}]
 *   properties:   [{propertyId, value}]
 *   customFields: {c1: value, ...}
 *   note:         {text, private}
 *   addToCart:    bool
 */
final class FamilyCreateService
{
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
     * @throws CreateRefusedException when anything entered cannot be saved as reviewed
     */
    public function create(array $input, User $user): Family
    {
        $this->errors = [];
        $data = $this->normalize($input, $user);
        if ($this->errors !== []) {
            $path = (string) array_key_first($this->errors);

            throw new CreateRefusedException($path, $this->errors[$path]);
        }

        $connection = Propel::getWriteConnection(FamilyTableMap::DATABASE_NAME);
        $connection->beginTransaction();
        try {
            $family = $this->saveFamily($data['family'], $user, $connection);
            $personCreate = new PersonCreateService();
            $people = [];
            foreach ($data['members'] as $index => $memberData) {
                $people[] = $personCreate->savePerson($memberData, (int) $family->getId(), 'members.' . $index . '.', $user, $connection);
            }

            foreach ($data['properties'] as [$propertyId, $value]) {
                if (!PropertyService::lockActive($propertyId, $connection)) {
                    throw new CreateRefusedException('properties', gettext('Property not found'));
                }
                (new RecordProperty())
                    ->setPropertyId($propertyId)
                    ->setRecordId((int) $family->getId())
                    ->setPropertyValue($value)
                    ->save($connection);
            }

            (new CustomFieldService())->saveCreateValues('family', (int) $family->getId(), $data['customFields']);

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

        $personCreate->announceCreated(...$people);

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

        $personCreate = new PersonCreateService();
        $members = [];
        $rawMembers = is_array($input['members'] ?? null) ? array_values($input['members']) : [];
        foreach ($rawMembers as $index => $rawMember) {
            $member = $personCreate->normalizePerson(is_array($rawMember) ? $rawMember : [], 'members.' . $index . '.', $family['name'], $user, $this->errors);
            if ($member !== null) {
                $members[$index] = $member;
            }
        }
        if ($members === []) {
            $this->errors['members'] = gettext('Add at least one family member');
        }

        $customFields = (new CustomFieldService())->checkCreateValues('family', is_array($input['customFields'] ?? null) ? $input['customFields'] : []);
        foreach ($customFields['errors'] as $fieldId => $message) {
            $this->errors['customFields.' . $fieldId] = $message;
        }

        $note = null;
        $noteText = trim((string) ($input['note']['text'] ?? ''));
        if ($noteText !== '') {
            if (!$user->canWriteNotes()) {
                $this->errors['note'] = gettext('You do not have permission to add notes');
            }
            $note = ['text' => InputUtils::sanitizeHTML($noteText), 'private' => !empty($input['note']['private'])];
        }

        return [
            'family' => $family,
            'members' => $members,
            'properties' => $this->normalizeProperties(is_array($input['properties'] ?? null) ? $input['properties'] : [], $user),
            'customFields' => $customFields['values'],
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
            $property = PropertyQuery::create()->filterByProClass(PropertyService::CLASS_FAMILY)
                ->filterByProActive(true)->findOneByProId($propertyId);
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
}
