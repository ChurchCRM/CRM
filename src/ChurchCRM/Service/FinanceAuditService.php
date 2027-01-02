<?php

namespace ChurchCRM\Service;

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\model\ChurchCRM\DepositQuery;
use ChurchCRM\model\ChurchCRM\FinanceAudit;
use ChurchCRM\model\ChurchCRM\FinanceAuditQuery;
use ChurchCRM\model\ChurchCRM\Map\FinanceAuditTableMap;
use ChurchCRM\model\ChurchCRM\Pledge;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\PledgeQuery;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;

/**
 * Append-only history of finance changes (finance_audit_faud).
 *
 * Callers record a change inside the transaction that makes it, so the log and
 * the rows never disagree. A caller without a session (a timer job, a webhook)
 * passes the acting person explicitly; 0 stands for the system.
 */
class FinanceAuditService
{
    public const ENTITY_PLEDGE_GROUP = 'pledge_group';
    public const ENTITY_DEPOSIT = 'deposit';
    public const ENTITY_PERSON = 'person';
    public const ENTITY_EXPENSE = 'expense';
    public const ENTITY_EXPENSE_BUDGET = 'expense_budget';

    public function record(
        string $action,
        string $entityType,
        string $entityId,
        ?array $before,
        ?array $after,
        ?int $actorPersonId = null,
        ?ConnectionInterface $con = null
    ): FinanceAudit {
        $con ??= Propel::getWriteConnection(FinanceAuditTableMap::DATABASE_NAME);
        $actorPersonId ??= self::currentActorId();

        return $con->transaction(function () use ($action, $entityType, $entityId, $before, $after, $actorPersonId, $con): FinanceAudit {
            self::lockActor($actorPersonId, $con);
            $entry = new FinanceAudit();
            $entry
                ->setDate(new \DateTimeImmutable())
                ->setActorPerId($actorPersonId)
                ->setAction($action)
                ->setEntityType($entityType)
                ->setEntityId($entityId)
                ->setBefore($before === null ? null : json_encode($before, JSON_THROW_ON_ERROR))
                ->setAfter($after === null ? null : json_encode($after, JSON_THROW_ON_ERROR))
                ->save($con);

            return $entry;
        });
    }

    /**
     * Locks the acting person's row for the rest of the transaction and checks they still exist.
     *
     * Lock order for every write that touches people, families and finance rows: family rows
     * (ascending id), then person rows (ascending id, the acting person among them), then
     * everything else, such as deposits, pledge rows and this history. Note writes, person
     * deletion and person merge lock families and then people; a finance write locks the family
     * it credits, then its donor and acting person, before any pledge row. A write that waits
     * here holds nothing a merge or deletion of this person still needs, and is refused once the
     * person is gone. The lock is exclusive, so a write that also credits the acting person locks
     * that row again without an upgrade; two writes by one person run one after the other.
     * A write that read anything before one of these waits makes its later checks (closed
     * deposits, duplicate check numbers) with locking reads, which see what committed meanwhile.
     * Ids of 0 and below are the system.
     *
     * @throws \UnexpectedValueException when the person no longer exists
     */
    public static function lockActor(?int $actorPersonId, ConnectionInterface $con): void
    {
        $actorPersonId ??= self::currentActorId();
        if ($actorPersonId <= 0) {
            return;
        }
        if (PersonQuery::create()->filterById($actorPersonId)->select(['Id'])->lockForUpdate()->findOne($con) === null) {
            throw new \UnexpectedValueException(gettext('The person making this change no longer exists, so it was not saved. Sign in again.'));
        }
    }

    /**
     * Points the entries a merged duplicate made at the person kept, the same human, so
     * history keeps naming who made each change. This is the one update the log allows,
     * and it is itself recorded: who merged, the removed and kept ids, and how many moved.
     *
     * @return int the entries moved
     */
    public function repointActor(int $duplicateId, int $winnerId, int $actorPersonId, ConnectionInterface $con): int
    {
        $moved = FinanceAuditQuery::create()->filterByActorPerId($duplicateId)->update(['ActorPerId' => $winnerId], $con);
        if ($moved > 0) {
            $this->record(
                'actor.merge',
                self::ENTITY_PERSON,
                (string) $winnerId,
                ['actorPersonId' => $duplicateId, 'entries' => $moved],
                ['actorPersonId' => $winnerId, 'entries' => $moved],
                $actorPersonId,
                $con
            );
        }

        return $moved;
    }

    /**
     * The rows of a pledge or payment group as the audit log stores them.
     *
     * @return array<int, array<string, mixed>>
     */
    public function snapshotGroup(string $groupKey, ?ConnectionInterface $con = null): array
    {
        $rows = PledgeQuery::create()->filterByGroupKey($groupKey)->orderById()->lockForUpdate()->find($con);

        return array_map(self::snapshotRow(...), iterator_to_array($rows));
    }

    /**
     * @return array<string, mixed>
     */
    public static function snapshotRow(Pledge $row): array
    {
        return [
            'id'            => (int) $row->getId(),
            'type'          => $row->getPledgeOrPayment(),
            'familyId'      => $row->getFamId() === null ? null : (int) $row->getFamId(),
            'personId'      => $row->getPerId() === null ? null : (int) $row->getPerId(),
            'fyId'          => $row->getFyId() === null ? null : (int) $row->getFyId(),
            'date'          => $row->getDate('Y-m-d'),
            'fundId'        => $row->getFundId() === null ? null : (int) $row->getFundId(),
            'amount'        => (float) $row->getAmount(),
            'nonDeductible' => (float) $row->getNondeductible(),
            'schedule'      => $row->getSchedule(),
            'installmentAmount' => $row->getInstallmentAmount() === null ? null : (float) $row->getInstallmentAmount(),
            'firstInstallment'  => $row->getFirstInstallment('Y-m-d'),
            'lastInstallment'   => $row->getLastInstallment('Y-m-d'),
            'method'        => $row->getMethod(),
            'checkNo'       => $row->getCheckNo(),
            'transferReference' => $row->getTransferReference(),
            'depositId'     => $row->getDepId() ? (int) $row->getDepId() : null,
            'comment'       => $row->getComment(),
        ];
    }

    /**
     * Changes to one entity, oldest first.
     *
     * @return array<int, array{date: string, actor: array{id: int, name: string}, action: string, before: mixed, after: mixed}>
     */
    public function history(string $entityType, string $entityId): array
    {
        $entries = FinanceAuditQuery::create()
            ->filterByEntityType($entityType)
            ->filterByEntityId($entityId)
            ->orderByDate(Criteria::ASC)
            ->orderById(Criteria::ASC)
            ->find();

        return $this->toHistory(iterator_to_array($entries));
    }

    /**
     * Payment groups removed with a deposit that no longer exists, newest deletion first,
     * one item per deleted deposit.
     *
     * @return array<int, array{depositId: int, date: string, actor: array{id: int, name: string}, payments: array<int, array{groupKey: string, rows: array<int, array<string, mixed>>}>}>
     */
    public function paymentsRemovedWithDeletedDeposits(?int $depositId = null): array
    {
        $entries = FinanceAuditQuery::create()
            ->filterByEntityType(self::ENTITY_PLEDGE_GROUP)
            ->filterByAction('payment.delete')
            ->orderByDate(Criteria::DESC)
            ->orderById(Criteria::DESC)
            ->find();

        $byDeposit = [];
        foreach ($entries as $entry) {
            $rows = json_decode((string) $entry->getBefore(), true) ?: [];
            $entryDepositId = (int) ($rows[0]['depositId'] ?? 0);
            if ($entryDepositId > 0 && ($depositId === null || $entryDepositId === $depositId)) {
                $byDeposit[$entryDepositId][] = $entry;
            }
        }
        if ($byDeposit === []) {
            return [];
        }

        foreach (DepositQuery::create()->filterById(array_keys($byDeposit), Criteria::IN)->find() as $deposit) {
            unset($byDeposit[(int) $deposit->getId()]);
        }

        $removed = [];
        foreach ($byDeposit as $removedDepositId => $depositEntries) {
            $history = $this->toHistory($depositEntries);
            $removed[] = [
                'depositId' => $removedDepositId,
                'date'      => $history[0]['date'],
                'actor'     => $history[0]['actor'],
                'payments'  => array_map(
                    static fn (FinanceAudit $entry, array $item): array => ['groupKey' => $entry->getEntityId(), 'rows' => $item['before']],
                    $depositEntries,
                    $history
                ),
            ];
        }

        return $removed;
    }

    /**
     * @param FinanceAudit[] $entries
     *
     * @return array<int, array{date: string, actor: array{id: int, name: string}, action: string, before: mixed, after: mixed}>
     */
    private function toHistory(array $entries): array
    {
        $actorIds = array_unique(array_map(static fn (FinanceAudit $e): int => (int) $e->getActorPerId(), $entries));
        $names = [];
        foreach (PersonQuery::create()->filterById($actorIds, Criteria::IN)->find() as $person) {
            $names[(int) $person->getId()] = $person->getFullName();
        }

        $history = [];
        foreach ($entries as $entry) {
            $actorId = (int) $entry->getActorPerId();
            $history[] = [
                'date'   => $entry->getDate(\DateTimeInterface::ATOM),
                'actor'  => ['id' => $actorId, 'name' => $names[$actorId] ?? ($actorId === 0 ? gettext('System') : gettext('Unknown'))],
                'action' => $entry->getAction(),
                'before' => $entry->getBefore() === null ? null : json_decode($entry->getBefore(), true),
                'after'  => $entry->getAfter() === null ? null : json_decode($entry->getAfter(), true),
            ];
        }

        return $history;
    }

    /**
     * The signed-in person, or 0 (the system) when there is no session.
     */
    public static function currentActorId(): int
    {
        try {
            return (int) AuthenticationManager::getCurrentUser()->getId();
        } catch (\Throwable) {
            return 0;
        }
    }
}
