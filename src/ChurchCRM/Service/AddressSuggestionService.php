<?php

namespace ChurchCRM\Service;

use ChurchCRM\data\Countries;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\AddressSuggestion;
use ChurchCRM\model\ChurchCRM\AddressSuggestionQuery;
use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\Map\AddressSuggestionTableMap;
use ChurchCRM\model\ChurchCRM\Note;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\Service\Geocoding\AddressComparator;
use ChurchCRM\Service\Geocoding\GeocodeResult;
use ChurchCRM\Utils\LoggerUtils;
use DateTimeImmutable;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;

/**
 * Address corrections proposed by geocoding. At most one is pending per record, and it only
 * applies to the address it was made against.
 */
class AddressSuggestionService
{
    private const string SETTING = 'bSuggestAddressCorrections';

    private const int MAX_LENGTH = 50;

    private const int MAX_FAMILY_STREET_LENGTH = 255;

    public function isEnabled(): bool
    {
        return SystemConfig::getBooleanValue(self::SETTING);
    }

    /** Replace the record's pending suggestion with what this geocode matched. */
    public function record(Family|Person $record, GeocodeResult $result): void
    {
        if (!$this->isEnabled()) {
            return;
        }

        try {
            $this->queryFor($record)->filterByStatus(AddressSuggestion::STATUS_PENDING)->delete();

            // A value too long for its column is not offered: saving it would cut it off.
            $values = array_filter(
                AddressComparator::differences($this->storedAddress($record), $result->address),
                static fn (string $value, string $field): bool => mb_strlen($value) <= ($field === 'street' && $record instanceof Family ? self::MAX_FAMILY_STREET_LENGTH : self::MAX_LENGTH),
                ARRAY_FILTER_USE_BOTH,
            );
            if ($values === [] || $this->wasRejected($record, $values)) {
                return;
            }

            $suggestion = new AddressSuggestion();
            $suggestion
                ->setFamId($record instanceof Family ? $record->getId() : null)
                ->setPerId($record instanceof Person ? $record->getId() : null)
                ->setProvider($result->provider)
                ->setAddress1($values['street'] ?? null)
                ->setCity($values['city'] ?? null)
                ->setState($values['state'] ?? null)
                ->setZip($values['zip'] ?? null)
                ->setCountry($values['country'] ?? null)
                ->setStatus(AddressSuggestion::STATUS_PENDING)
                ->setAddressHash($this->addressHash($record))
                ->setDateCreated(new DateTimeImmutable());
            $suggestion->save();
        } catch (\Throwable $e) {
            // A suggestion is optional; the geocode it came from has already been saved.
            LoggerUtils::getAppLogger()->warning('Address suggestion could not be stored', ['exception' => $e]);
        }
    }

    public function pendingFor(Family|Person $record): ?array
    {
        if (!$this->isEnabled()) {
            return null;
        }

        $suggestion = $this->queryFor($record)->filterByStatus(AddressSuggestion::STATUS_PENDING)->findOne();

        return $suggestion !== null && $suggestion->getAddressHash() === $this->addressHash($record)
            ? $this->describe($suggestion, $record)
            : null;
    }

    /** @return list<array<string, mixed>> every suggestion still waiting for a person to decide */
    public function pending(): array
    {
        if (!$this->isEnabled()) {
            return [];
        }

        $suggestions = AddressSuggestionQuery::create()
            ->filterByStatus(AddressSuggestion::STATUS_PENDING)
            ->orderById()
            ->find();

        $familyIds = [];
        $personIds = [];
        foreach ($suggestions as $suggestion) {
            if ($suggestion->getFamId() !== null) {
                $familyIds[] = $suggestion->getFamId();
            } else {
                $personIds[] = $suggestion->getPerId();
            }
        }

        $families = [];
        foreach (FamilyQuery::create()->filterById($familyIds)->filterByDateDeactivated(null)->find() as $family) {
            $families[$family->getId()] = $family;
        }
        $people = [];
        $living = PersonQuery::create()->filterById($personIds)->filterByDateDeactivated(null)->filterByDateDeceased(null);
        foreach ($living->find() as $person) {
            $people[$person->getId()] = $person;
        }

        $pending = [];
        foreach ($suggestions as $suggestion) {
            $record = $suggestion->getFamId() !== null
                ? ($families[$suggestion->getFamId()] ?? null)
                : ($people[$suggestion->getPerId()] ?? null);
            if ($record !== null && $suggestion->getAddressHash() === $this->addressHash($record)) {
                $pending[] = $this->describe($suggestion, $record);
            }
        }

        return $pending;
    }

    /**
     * Write the suggested values to the record and close the suggestion.
     *
     * @return bool false when there is no pending suggestion for the record's current address
     */
    public function accept(int $id, int $userId): bool
    {
        return $this->resolve($id, $userId, AddressSuggestion::STATUS_ACCEPTED);
    }

    /** Close the suggestion and leave the record as it is. */
    public function reject(int $id, int $userId): bool
    {
        return $this->resolve($id, $userId, AddressSuggestion::STATUS_REJECTED);
    }

    private function resolve(int $id, int $userId, string $status): bool
    {
        if (!$this->isEnabled()) {
            return false;
        }

        $connection = Propel::getWriteConnection(AddressSuggestionTableMap::DATABASE_NAME);
        $connection->beginTransaction();
        try {
            $suggestion = AddressSuggestionQuery::create()
                ->filterById($id)
                ->filterByStatus(AddressSuggestion::STATUS_PENDING)
                ->lockForUpdate()
                ->findOne($connection);
            $record = null;
            if ($suggestion !== null) {
                // Locked, so an address edit cannot land between the hash check and the write.
                $query = $suggestion->getFamId() !== null
                    ? FamilyQuery::create()->filterById($suggestion->getFamId())
                    : PersonQuery::create()->filterById($suggestion->getPerId());
                $record = $query->lockForUpdate()->findOne($connection);
            }
            if ($record === null || $suggestion->getAddressHash() !== $this->addressHash($record)) {
                $connection->rollBack();

                return false;
            }

            if ($status === AddressSuggestion::STATUS_ACCEPTED) {
                $this->apply($suggestion, $record, $userId, $connection);
            }

            $suggestion
                ->setStatus($status)
                ->setDateResolved(new DateTimeImmutable())
                ->setResolvedBy($userId);
            $suggestion->save($connection);
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        LoggerUtils::getAppLogger()->info('Address suggestion ' . $status, [
            'suggestionId' => $id,
            'recordType'   => $record instanceof Family ? 'family' : 'person',
            'recordId'     => $record->getId(),
            'userId'       => $userId,
        ]);

        return true;
    }

    private function apply(AddressSuggestion $suggestion, Family|Person $record, int $userId, ConnectionInterface $connection): void
    {
        $setters = ['street' => 'setAddress1', 'city' => 'setCity', 'state' => 'setState', 'zip' => 'setZip', 'country' => 'setCountry'];
        foreach ($suggestion->getValues() as $field => $value) {
            if ($value !== null) {
                $record->{$setters[$field]}($value);
            }
        }

        // The coordinates came from the same match, so the address change must not discard them.
        if ($record->hasLatitudeAndLongitude()) {
            $record->setGeocodeTriedAt(new DateTimeImmutable());
        }
        $record->setDateLastEdited(new DateTimeImmutable());
        $record->setEditedBy($userId);
        $record->saveWithoutUpdateNote($connection);

        $note = new Note();
        $note->setType('edit');
        $note->setText(gettext('Address updated from a geocoding suggestion'));
        $note->setEnteredBy($userId);
        $note->setDateEntered(new DateTimeImmutable());
        if ($record instanceof Family) {
            $note->setFamId($record->getId());
        } else {
            $note->setPerId($record->getId());
        }
        $note->save($connection);
    }

    private function queryFor(Family|Person $record): AddressSuggestionQuery
    {
        $query = AddressSuggestionQuery::create();

        return $record instanceof Family ? $query->filterByFamId($record->getId()) : $query->filterByPerId($record->getId());
    }

    /** @param array<string, string> $values */
    private function wasRejected(Family|Person $record, array $values): bool
    {
        $rejected = $this->queryFor($record)
            ->filterByStatus(AddressSuggestion::STATUS_REJECTED)
            ->filterByAddressHash($this->addressHash($record))
            ->find();
        foreach ($rejected as $suggestion) {
            if (array_filter($suggestion->getValues(), static fn (?string $value): bool => $value !== null) == $values) {
                return true;
            }
        }

        return false;
    }

    /** @return array{street: string, city: string, state: string, zip: string, country: string} */
    private function storedAddress(Family|Person $record): array
    {
        return [
            'street'  => (string) $record->getAddress1(),
            'city'    => (string) $record->getCity(),
            'state'   => (string) $record->getState(),
            'zip'     => (string) $record->getZip(),
            'country' => (string) $record->getCountry(),
        ];
    }

    private function addressHash(Family|Person $record): string
    {
        return sha1(json_encode(array_values($this->storedAddress($record)), JSON_THROW_ON_ERROR));
    }

    private function describe(AddressSuggestion $suggestion, Family|Person $record): array
    {
        $labels = ['street' => gettext('Address'), 'city' => gettext('City'), 'state' => gettext('State'), 'zip' => gettext('Zip'), 'country' => gettext('Country')];
        $stored = $this->storedAddress($record);

        $changes = [];
        foreach ($suggestion->getValues() as $field => $value) {
            if ($value === null) {
                continue;
            }
            $changes[] = [
                'field' => $field,
                'label' => $labels[$field],
                'from'  => $field === 'country' ? Countries::toName($stored[$field]) : $stored[$field],
                'to'    => $field === 'country' ? Countries::toName($value) : $value,
            ];
        }

        $isFamily = $record instanceof Family;

        return [
            'id'       => $suggestion->getId(),
            'type'     => $isFamily ? 'family' : 'person',
            'recordId' => $record->getId(),
            'name'     => $isFamily ? (string) $record->getName() : $record->getFullName(),
            'address'  => (string) $record->getAddress(),
            'url'      => SystemURLs::getRootPath() . ($isFamily ? '/people/family/' : '/people/view/') . $record->getId(),
            'provider' => $suggestion->getProvider(),
            'changes'  => $changes,
        ];
    }
}
