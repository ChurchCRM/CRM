<?php

namespace ChurchCRM\Service;

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\model\ChurchCRM\FinanceAudit;
use ChurchCRM\model\ChurchCRM\FinanceAuditQuery;
use ChurchCRM\model\ChurchCRM\Pledge;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\PledgeQuery;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Connection\ConnectionInterface;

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

    public function record(
        string $action,
        string $entityType,
        string $entityId,
        ?array $before,
        ?array $after,
        ?int $actorPersonId = null,
        ?ConnectionInterface $con = null
    ): FinanceAudit {
        $entry = new FinanceAudit();
        $entry
            ->setDate(new \DateTimeImmutable())
            ->setActorPerId($actorPersonId ?? self::currentActorId())
            ->setAction($action)
            ->setEntityType($entityType)
            ->setEntityId($entityId)
            ->setBefore($before === null ? null : json_encode($before, JSON_THROW_ON_ERROR))
            ->setAfter($after === null ? null : json_encode($after, JSON_THROW_ON_ERROR))
            ->save($con);

        return $entry;
    }

    /**
     * The rows of a pledge or payment group as the audit log stores them.
     *
     * @return array<int, array<string, mixed>>
     */
    public function snapshotGroup(string $groupKey, ?ConnectionInterface $con = null): array
    {
        $rows = PledgeQuery::create()->filterByGroupKey($groupKey)->orderById()->lockForUpdate()->find($con);

        return array_map([self::class, 'snapshotRow'], iterator_to_array($rows));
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

        $actorIds = array_unique(array_map(static fn (FinanceAudit $e): int => (int) $e->getActorPerId(), iterator_to_array($entries)));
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
        } catch (\Throwable $e) {
            return 0;
        }
    }
}
