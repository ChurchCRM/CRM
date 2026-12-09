<?php

namespace ChurchCRM\Service;

use ChurchCRM\model\ChurchCRM\DonationFundQuery;
use ChurchCRM\model\ChurchCRM\EmailLogQuery;
use ChurchCRM\model\ChurchCRM\EventAttendQuery;
use ChurchCRM\model\ChurchCRM\EventAudienceQuery;
use ChurchCRM\model\ChurchCRM\EventQuery;
use ChurchCRM\model\ChurchCRM\EventTypeQuery;
use ChurchCRM\model\ChurchCRM\FamilyCustomQuery;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\GroupPropMasterQuery;
use ChurchCRM\model\ChurchCRM\GroupQuery;
use ChurchCRM\model\ChurchCRM\ImportBatch;
use ChurchCRM\model\ChurchCRM\ImportBatchQuery;
use ChurchCRM\model\ChurchCRM\ListOptionQuery;
use ChurchCRM\model\ChurchCRM\Map\ImportBatchTableMap;
use ChurchCRM\model\ChurchCRM\NoteQuery;
use ChurchCRM\model\ChurchCRM\Person2group2roleP2g2rQuery;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\PledgeQuery;
use ChurchCRM\model\ChurchCRM\PropertyQuery;
use ChurchCRM\model\ChurchCRM\RecordPropertyQuery;
use ChurchCRM\model\ChurchCRM\UserQuery;
use ChurchCRM\model\ChurchCRM\VolunteerScheduleQuery;
use ChurchCRM\model\ChurchCRM\VolunteerTeamQuery;
use ChurchCRM\Utils\DateTimeUtils;
use DomainException;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\ActiveQuery\ModelCriteria;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;

final class ImportBatchService
{
    public static function start(string $filename, ConnectionInterface $connection): int
    {
        $filename = basename(str_replace('\\', '/', mb_scrub($filename, 'UTF-8')));
        $batch = (new ImportBatch())
            ->setSourceFile(mb_substr($filename, 0, 255))
            ->setCreatedAt(DateTimeUtils::getNowDateTime());
        $batch->save($connection);

        return $batch->getId();
    }

    public static function finish(int $id, ConnectionInterface $connection): void
    {
        $counts = [];
        foreach (self::queries($id) as $kind => $query) {
            $counts[$kind] = $query->count($connection);
        }
        ImportBatchQuery::create()->findPk($id, $connection)->setRecordCounts(json_encode($counts, JSON_THROW_ON_ERROR))->save($connection);
    }

    public function preview(int $id): ?array
    {
        $connection = Propel::getReadConnection(ImportBatchTableMap::DATABASE_NAME);
        $batch = ImportBatchQuery::create()->findPk($id, $connection);
        if ($batch === null) {
            return null;
        }

        return ['batch' => $batch] + self::summary($id, self::records($id, $connection), $connection);
    }

    public function remove(int $id, string $confirmation): void
    {
        $connection = Propel::getWriteConnection(ImportBatchTableMap::DATABASE_NAME);
        $photos = $connection->transaction(function () use ($id, $confirmation, $connection): array {
            $batch = ImportBatchQuery::create()->filterById($id)->lockForUpdate()->findOne($connection);
            if ($batch === null) {
                return [];
            }

            $records = self::records($id, $connection, lock: true);
            if (!hash_equals(self::summary($id, $records, $connection)['confirmation'], $confirmation)) {
                throw new DomainException(gettext('The records in this import batch changed. Review the updated counts before removing it.'));
            }

            self::assertIndependent($records, $id, $connection);
            $photos = [];
            foreach (['attendance', 'memberships', 'group_roles'] as $kind) {
                $records[$kind]->delete($connection);
            }
            RecordPropertyQuery::create()->filterByImportBatchId($id)->delete($connection);
            self::removeFinance($records, $connection);
            $records['groups']->delete($connection);
            foreach ($records['people'] as $person) {
                $photos[] = $person->getPhoto();
                $person->delete($connection);
            }
            foreach ($records['families'] as $family) {
                $photos[] = $family->getPhoto();
                PersonDeletionService::assertFamilyNotesCanBeDeleted($family->getId(), $connection);
                FamilyCustomQuery::create()->filterByFamId($family->getId())->delete($connection);
                NoteQuery::create()->filterByFamId($family->getId())->delete($connection);
                $family->delete($connection);
            }
            $batch->delete($connection);

            return $photos;
        });

        foreach ($photos as $photo) {
            $photo?->delete();
        }
    }

    public static function labels(): array
    {
        return [
            'families' => gettext('Families'),
            'people' => gettext('People'),
            'groups' => gettext('Groups'),
            'group_roles' => gettext('Group Roles'),
            'memberships' => gettext('Group Memberships'),
            'properties' => gettext('Property Assignments'),
            'attendance' => gettext('Attendance'),
            'pledges' => gettext('Pledges'),
            'payments' => gettext('Payments'),
            'funds' => gettext('Donation Funds'),
        ];
    }

    private static function queries(int $id): array
    {
        return [
            'families' => FamilyQuery::create()->filterByImportBatchId($id)->orderById(),
            'people' => PersonQuery::create()->filterByImportBatchId($id)->orderById(),
            'groups' => GroupQuery::create()->filterByImportBatchId($id)->orderById(),
            'group_roles' => ListOptionQuery::create()->filterByImportBatchId($id)->orderById()->orderByOptionId(),
            'memberships' => Person2group2roleP2g2rQuery::create()->filterByImportBatchId($id)->orderByPersonId()->orderByGroupId(),
            'properties' => RecordPropertyQuery::create()->filterByImportBatchId($id)->orderByPropertyId()->orderByRecordId(),
            'attendance' => EventAttendQuery::create()->filterByImportBatchId($id)->orderByAttendId(),
            'pledges' => PledgeQuery::create()->filterByImportBatchId($id)->filterByPledgeOrPayment('Pledge')->orderById(),
            'payments' => PledgeQuery::create()->filterByImportBatchId($id)->filterByPledgeOrPayment('Payment')->orderById(),
            'funds' => DonationFundQuery::create()->filterByImportBatchId($id)->orderById(),
        ];
    }

    private static function records(int $id, ConnectionInterface $connection, bool $lock = false): array
    {
        $records = [];
        foreach (self::queries($id) as $kind => $query) {
            $records[$kind] = ($lock ? $query->lockForUpdate() : $query)->find($connection);
        }

        return $records;
    }

    private static function summary(int $id, array $records, ConnectionInterface $connection): array
    {
        $counts = [];
        $keys = [];
        foreach ($records as $kind => $rows) {
            $counts[$kind] = $rows->count();
            $keys[$kind] = $rows->getPrimaryKeys(false);
        }

        $attached = self::attached($id, $records, $connection);
        $keys['logins'] = array_map(
            static fn (array $login): array => [$login['personId'], $login['userName']],
            $attached['logins'],
        );
        $keys['custom_people'] = $attached['customPeople'];
        $keys['custom_families'] = $attached['customFamilies'];
        $keys['later_properties'] = $attached['laterProperties'];

        return [
            'counts' => $counts,
            'confirmation' => hash('sha256', json_encode([$id, $keys], JSON_THROW_ON_ERROR)),
            'attached' => [
                'logins' => array_map(
                    static fn (array $login): array => [
                        'userName' => $login['userName'],
                        'personName' => $login['personName'],
                    ],
                    $attached['logins'],
                ),
                'customValues' => count($attached['customPeople']) + count($attached['customFamilies']),
                'properties' => count($attached['laterProperties']),
            ],
        ];
    }

    /**
     * Rows that deleting these people and families removes, other than rows this batch created.
     *
     * A login is never part of an import. Custom field values have no batch id.
     * Person property assignments from a later edit, or from another batch, are deleted
     * with the person and are not in the batch counts.
     *
     * @return array{
     *     logins: list<array{personId: int, userName: string, personName: string}>,
     *     customPeople: list<array{0: int, 1: string}>,
     *     customFamilies: list<array{0: int, 1: string}>,
     *     laterProperties: list<array{0: int, 1: int}>
     * }
     */
    private static function attached(int $id, array $records, ConnectionInterface $connection): array
    {
        $personIds = array_map(static fn ($personId): int => (int) $personId, $records['people']->getPrimaryKeys(false));
        $familyIds = array_map(static fn ($familyId): int => (int) $familyId, $records['families']->getPrimaryKeys(false));
        $names = [];
        foreach ($records['people'] as $person) {
            $names[(int) $person->getId()] = $person->getFullName();
        }

        $logins = [];
        if ($personIds !== []) {
            foreach (
                UserQuery::create()
                    ->filterByPersonId($personIds, Criteria::IN)
                    ->orderByUserName()
                    ->select(['PersonId', 'UserName'])
                    ->find($connection) as $user
            ) {
                $personId = (int) $user['PersonId'];
                $logins[] = [
                    'personId' => $personId,
                    'userName' => (string) $user['UserName'],
                    'personName' => $names[$personId] ?? '',
                ];
            }
        }

        $customFields = new CustomFieldService();
        $personPropertyIds = [];
        foreach (PropertyQuery::create()->filterByProClass('p')->select(['ProId'])->find($connection) as $propertyId) {
            $personPropertyIds[] = (int) $propertyId;
        }

        $laterProperties = [];
        if ($personIds !== [] && $personPropertyIds !== []) {
            foreach (
                self::outsideBatch(
                    RecordPropertyQuery::create()
                        ->filterByRecordId($personIds, Criteria::IN)
                        ->filterByPropertyId($personPropertyIds, Criteria::IN)
                        ->orderByPropertyId()
                        ->orderByRecordId(),
                    $id,
                )->select(['PropertyId', 'RecordId'])->find($connection) as $row
            ) {
                $laterProperties[] = [(int) $row['PropertyId'], (int) $row['RecordId']];
            }
        }

        return [
            'logins' => $logins,
            'customPeople' => $customFields->storedPersonValueKeys($personIds, $connection),
            'customFamilies' => $customFields->storedFamilyValueKeys($familyIds, $connection),
            'laterProperties' => $laterProperties,
        ];
    }

    private static function assertIndependent(array $records, int $id, ConnectionInterface $connection): void
    {
        $familyIds = $records['families']->getPrimaryKeys(false);
        $personIds = $records['people']->getPrimaryKeys(false);
        $groupIds = $records['groups']->getPrimaryKeys(false);
        $fundIds = $records['funds']->getPrimaryKeys(false);
        $roleListIds = array_unique(array_column($records['group_roles']->getPrimaryKeys(false), 0));

        // The normal delete hooks may cascade. Refuse when an independent row still relies on an imported parent.
        if (($familyIds !== [] && (
            self::outsideBatch(PersonQuery::create()->filterByFamId($familyIds), $id)->exists($connection)
            || self::outsideBatch(PledgeQuery::create()->filterByFamId($familyIds), $id)->exists($connection)
            || EmailLogQuery::create()->filterByFamId($familyIds)->exists($connection)
        )) || ($personIds !== [] && (
            self::outsideBatch(Person2group2roleP2g2rQuery::create()->filterByPersonId($personIds), $id)->exists($connection)
            || EmailLogQuery::create()->filterByPerId($personIds)->exists($connection)
            || EventQuery::create()->filterByPrimaryContactPersonId($personIds)->exists($connection)
            || EventQuery::create()->filterBySecondaryContactPersonId($personIds)->exists($connection)
        )) || ($groupIds !== [] && (
            self::outsideBatch(Person2group2roleP2g2rQuery::create()->filterByGroupId($groupIds), $id)->exists($connection)
            || EventAudienceQuery::create()->filterByGroupId($groupIds)->exists($connection)
            || EventTypeQuery::create()->filterByGroupId($groupIds)->exists($connection)
            || VolunteerScheduleQuery::create()->filterByGroupId($groupIds)->exists($connection)
            || VolunteerTeamQuery::create()->filterByClassGroupId($groupIds)->exists($connection)
            || GroupPropMasterQuery::create()->filterByGrpId($groupIds)->exists($connection)
        )) || ($roleListIds !== [] && self::outsideBatch(GroupQuery::create()->filterByRoleListId($roleListIds), $id)->exists($connection))
            || ($fundIds !== [] && self::outsideBatch(PledgeQuery::create()->filterByFundId($fundIds), $id)->exists($connection))) {
            throw new DomainException(gettext('Other records still use data from this import. Remove the dependent import batches or reassign those records first.'));
        }
    }

    private static function outsideBatch(ModelCriteria $query, int $id): ModelCriteria
    {
        return $query->combineFilters(Criteria::LOGICAL_OR)
            ->filterByImportBatchId(null, Criteria::ISNULL)
            ->filterByImportBatchId($id, Criteria::NOT_EQUAL)
            ->endCombineFilters();
    }

    private static function removeFinance(array $records, ConnectionInterface $connection): void
    {
        $audit = new FinanceAuditService();
        $removed = [];
        foreach (['pledges', 'payments'] as $kind) {
            foreach ($records[$kind] as $row) {
                if ($row->getDepId()) {
                    throw new DomainException(gettext('A payment from this import is linked to a deposit. Move it out of the deposit before removing the batch.'));
                }
                $removed[$row->getGroupKey()][] = FinanceAuditService::snapshotRow($row);
                $row->delete($connection);
            }
        }
        foreach ($removed as $key => $rows) {
            $audit->record(strtolower($rows[0]['type']) . '.delete', FinanceAuditService::ENTITY_PLEDGE_GROUP, (string) $key, $rows, null, null, $connection);
        }
        $records['funds']->delete($connection);
    }
}
