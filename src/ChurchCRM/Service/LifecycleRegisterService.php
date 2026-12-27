<?php

namespace ChurchCRM\Service;

use ChurchCRM\Exceptions\RegisterEntryRefusedException;
use ChurchCRM\model\ChurchCRM\LifecycleRecord;
use ChurchCRM\model\ChurchCRM\LifecycleRecordQuery;
use ChurchCRM\model\ChurchCRM\LifecycleType;
use ChurchCRM\model\ChurchCRM\LifecycleTypeQuery;
use ChurchCRM\model\ChurchCRM\Map\LifecycleRecordTableMap;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\InputUtils;
use Propel\Runtime\ActiveQuery\Criteria;

/**
 * The church register: baptisms, marriages, funerals and other milestones
 * recorded as entries on a person.
 *
 * A marriage is one entry on one person with the partner linked or named, and
 * shows on both records. The family wedding date stays the anniversary date: a
 * marriage entry fills it only when it is blank. A funeral entry never sets the
 * date deceased.
 */
class LifecycleRegisterService
{
    private const TEXT_LIMITS = [
        'partnerName' => 150,
        'officiantName' => 150,
        'witnesses' => 500,
        'place' => 255,
        'volume' => 20,
        'page' => 20,
        'entryNumber' => 20,
        'remarks' => 1000,
    ];

    /** @return list<LifecycleType> */
    public function types(bool $activeOnly = true): array
    {
        $query = LifecycleTypeQuery::create()->orderBySortOrder()->orderById();
        if ($activeOnly) {
            $query->filterByActive(true);
        }

        return iterator_to_array($query->find(), false);
    }

    /** @return list<array{id: int, name: string, kind: string}> */
    public function typeChoices(): array
    {
        return array_map(
            static fn (LifecycleType $type): array => [
                'id' => (int) $type->getId(),
                'name' => $type->getDisplayName(),
                'kind' => (string) $type->getKind(),
            ],
            $this->types()
        );
    }

    /**
     * Entries where the person is the subject or the marriage partner, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function entriesForPerson(int $personId): array
    {
        $records = LifecycleRecordQuery::create()
            ->filterByPersonId($personId)
            ->_or()
            ->filterByPartnerPersonId($personId)
            ->joinWithType()
            ->orderByDate(Criteria::DESC)
            ->orderById(Criteria::DESC)
            ->find();

        $entries = [];
        foreach ($records as $record) {
            $entries[] = $this->present($record, $personId);
        }

        return $entries;
    }

    public function findForPerson(Person $person, int $entryId): ?LifecycleRecord
    {
        $record = LifecycleRecordQuery::create()->findPk($entryId);
        if ($record === null) {
            return null;
        }
        $personId = (int) $person->getId();

        return (int) $record->getPersonId() === $personId || (int) $record->getPartnerPersonId() === $personId ? $record : null;
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return list<array{type: string, message: string}> what the save changed or left alone beyond the entry
     */
    public function add(Person $person, array $input, int $actorId): array
    {
        $record = new LifecycleRecord();
        $record->setPersonId((int) $person->getId());
        $record->setDateEntered(DateTimeUtils::getNowDateTime());
        $record->setEnteredBy($actorId);
        $type = $this->apply($record, $person, $input);
        $record->save();

        return $this->afterSave($record, $type, $person);
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return list<array{type: string, message: string}>
     */
    public function update(LifecycleRecord $record, array $input, int $actorId): array
    {
        $subject = PersonQuery::create()->findPk((int) $record->getPersonId());
        $type = $this->apply($record, $subject, $input);
        $record->setDateLastEdited(DateTimeUtils::getNowDateTime());
        $record->setEditedBy($actorId);
        $record->save();

        return $this->afterSave($record, $type, $subject);
    }

    /** The family wedding date and date deceased stay as they are. */
    public function remove(LifecycleRecord $record): void
    {
        $record->delete();
    }

    /**
     * Register rows for one year, by date.
     *
     * @return list<array<string, mixed>>
     */
    public function register(int $year, int $typeId = 0): array
    {
        $query = LifecycleRecordQuery::create()
            ->filterByDate(['min' => sprintf('%04d-01-01', $year), 'max' => sprintf('%04d-12-31', $year)])
            ->joinWithType()
            ->joinWithPerson()
            ->orderByDate()
            ->orderById();
        if ($typeId > 0) {
            $query->filterByTypeId($typeId);
        }

        $rows = [];
        foreach ($query->find() as $record) {
            $rows[] = $this->present($record, (int) $record->getPersonId());
        }

        return $rows;
    }

    /**
     * Entries per type in a year. Every active type is listed, with zero when
     * nothing was recorded; a hidden type appears only when it has entries.
     *
     * @return list<array{id: int, name: string, count: int}>
     */
    public function countsForYear(int $year): array
    {
        $counts = LifecycleRecordQuery::create()
            ->filterByDate(['min' => sprintf('%04d-01-01', $year), 'max' => sprintf('%04d-12-31', $year)])
            ->groupByTypeId()
            ->withColumn('COUNT(*)', 'entries')
            ->select(['TypeId', 'entries'])
            ->find()
            ->toArray();
        $byType = [];
        foreach ($counts as $row) {
            $byType[(int) $row['TypeId']] = (int) $row['entries'];
        }

        $tiles = [];
        foreach ($this->types(false) as $type) {
            $count = $byType[(int) $type->getId()] ?? 0;
            if ($type->getActive() || $count > 0) {
                $tiles[] = ['id' => (int) $type->getId(), 'name' => $type->getDisplayName(), 'count' => $count];
            }
        }

        return $tiles;
    }

    /**
     * Years that hold entries, newest first, always including the current year.
     *
     * @return list<int>
     */
    public function years(): array
    {
        $years = array_map(
            intval(...),
            LifecycleRecordQuery::create()
                ->setDistinct()
                ->withColumn('YEAR(' . LifecycleRecordTableMap::COL_LCR_DATE . ')', 'entryYear')
                ->select(['entryYear'])
                ->find()
                ->toArray()
        );
        $years[] = DateTimeUtils::getCurrentYear();
        $years = array_values(array_unique($years));
        rsort($years);

        return $years;
    }

    /** @return array<string, mixed> */
    private function present(LifecycleRecord $record, int $viewerPersonId): array
    {
        $type = $record->getType();
        $subject = $record->getPerson();
        $isPartnerView = (int) $record->getPartnerPersonId() === $viewerPersonId && (int) $record->getPersonId() !== $viewerPersonId;
        $date = $record->getDate('Y-m-d');

        return [
            'id' => (int) $record->getId(),
            'typeId' => (int) $record->getTypeId(),
            'typeName' => $type->getDisplayName(),
            'kind' => (string) $type->getKind(),
            'date' => $date,
            'dateLabel' => DateTimeUtils::formatDate($date),
            'personId' => (int) $record->getPersonId(),
            'personName' => $subject?->getFullName() ?? '',
            'partnerId' => $record->getPartnerPersonId() === null ? null : (int) $record->getPartnerPersonId(),
            'partnerName' => (string) $record->getPartnerName(),
            'officiantId' => $record->getOfficiantPersonId() === null ? null : (int) $record->getOfficiantPersonId(),
            'officiantName' => (string) $record->getOfficiantName(),
            'witnesses' => (string) $record->getWitnesses(),
            'place' => (string) $record->getPlace(),
            'volume' => (string) $record->getVolume(),
            'page' => (string) $record->getPage(),
            'entryNumber' => (string) $record->getEntryNumber(),
            'reference' => self::reference($record),
            'remarks' => (string) $record->getRemarks(),
            'asPartner' => $isPartnerView,
        ];
    }

    /** Volume, page and entry as one register reference, e.g. "Vol. 3, p. 12, no. 45". */
    public static function reference(LifecycleRecord $record): string
    {
        $parts = [];
        if ((string) $record->getVolume() !== '') {
            $parts[] = sprintf(gettext('Vol. %s'), $record->getVolume());
        }
        if ((string) $record->getPage() !== '') {
            $parts[] = sprintf(gettext('p. %s'), $record->getPage());
        }
        if ((string) $record->getEntryNumber() !== '') {
            $parts[] = sprintf(gettext('no. %s'), $record->getEntryNumber());
        }

        return implode(', ', $parts);
    }

    /** @param array<string, mixed> $input */
    private function apply(LifecycleRecord $record, ?Person $subject, array $input): LifecycleType
    {
        $type = LifecycleTypeQuery::create()->findPk((int) ($input['typeId'] ?? 0));
        $keepsHiddenType = $type !== null && !$record->isNew() && (int) $type->getId() === (int) $record->getTypeId();
        if ($type === null || (!$type->getActive() && !$keepsHiddenType)) {
            throw new RegisterEntryRefusedException(gettext('Choose a register type.'));
        }

        $date = DateTimeUtils::parseIsoDate($input['date'] ?? null, 1600);
        if ($date === '') {
            throw new RegisterEntryRefusedException(gettext('Enter the date of the entry.'));
        }

        $text = [];
        foreach (self::TEXT_LIMITS as $field => $limit) {
            $value = InputUtils::sanitizeText(is_scalar($input[$field] ?? null) ? (string) $input[$field] : '');
            if (mb_strlen($value) > $limit) {
                throw new RegisterEntryRefusedException(sprintf(gettext('%1$s is longer than %2$d characters.'), $this->fieldLabel($field), $limit));
            }
            $text[$field] = $value === '' ? null : $value;
        }

        $officiant = $this->linkedPerson($input['officiantId'] ?? null);
        $officiantName = $officiant?->getFullName() ?? $text['officiantName'];

        $partner = null;
        $partnerName = null;
        if ($type->isMarriage()) {
            $partner = $this->linkedPerson($input['partnerId'] ?? null);
            if ($partner !== null && $subject !== null && (int) $partner->getId() === (int) $subject->getId()) {
                throw new RegisterEntryRefusedException(gettext('A marriage partner must be another person.'));
            }
            $partnerName = $partner?->getFullName() ?? $text['partnerName'];
            if ($partnerName === null) {
                throw new RegisterEntryRefusedException(gettext('Choose or name the marriage partner.'));
            }
        }

        $record->setTypeId((int) $type->getId());
        $record->setDate($date);
        $record->setPartnerPersonId($partner === null ? null : (int) $partner->getId());
        $record->setPartnerName($partnerName);
        $record->setOfficiantPersonId($officiant === null ? null : (int) $officiant->getId());
        $record->setOfficiantName($officiantName);
        $record->setWitnesses($text['witnesses']);
        $record->setPlace($text['place']);
        $record->setVolume($text['volume']);
        $record->setPage($text['page']);
        $record->setEntryNumber($text['entryNumber']);
        $record->setRemarks($text['remarks']);

        return $type;
    }

    private function linkedPerson(mixed $id): ?Person
    {
        $personId = is_numeric($id) ? (int) $id : 0;
        if ($personId <= 0) {
            return null;
        }
        $person = PersonQuery::create()->findPk($personId);
        if ($person === null) {
            throw new RegisterEntryRefusedException(gettext('Person not found'));
        }

        return $person;
    }

    /** @return list<array{type: string, message: string}> */
    private function afterSave(LifecycleRecord $record, LifecycleType $type, ?Person $subject): array
    {
        if ($subject === null) {
            return [];
        }
        if ($type->isFuneral() && !$subject->isDeceased()) {
            return [[
                'type' => 'warning',
                'message' => sprintf(gettext('No date of death is recorded for %s. Record it in the person editor; the funeral entry does not set it.'), $subject->getFullName()),
            ]];
        }
        if (!$type->isMarriage()) {
            return [];
        }

        $partner = $record->getPartnerPersonId() === null ? null : PersonQuery::create()->findPk((int) $record->getPartnerPersonId());
        $family = $subject->getFamily();
        if ($partner === null || $family === null || (int) $partner->getFamId() !== (int) $family->getId()) {
            return [[
                'type' => 'info',
                'message' => gettext('The partners are not in the same family, so no family wedding date was changed.'),
            ]];
        }

        $entryDate = (string) $record->getDate('Y-m-d');
        $familyDate = $family->getWeddingdate('Y-m-d');
        if ($familyDate === null || $familyDate === '') {
            $family->setWeddingdate($entryDate);
            $family->save();

            return [[
                'type' => 'success',
                'message' => sprintf(gettext('The %1$s family wedding date was blank and is now %2$s.'), $family->getName(), DateTimeUtils::formatDate($entryDate)),
            ]];
        }
        if ($familyDate !== $entryDate) {
            return [[
                'type' => 'warning',
                'message' => sprintf(gettext('The %1$s family wedding date is %2$s. It was not changed; anniversaries use the family date.'), $family->getName(), DateTimeUtils::formatDate($familyDate)),
            ]];
        }

        return [];
    }

    private function fieldLabel(string $field): string
    {
        return match ($field) {
            'partnerName' => gettext('Partner'),
            'officiantName' => gettext('Officiant'),
            'witnesses' => gettext('Witnesses or sponsors'),
            'place' => gettext('Place'),
            'volume' => gettext('Volume'),
            'page' => gettext('Page'),
            'entryNumber' => gettext('Entry number'),
            default => gettext('Remarks'),
        };
    }
}
