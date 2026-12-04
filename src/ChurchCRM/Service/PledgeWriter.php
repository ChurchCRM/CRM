<?php

namespace ChurchCRM\Service;

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\PledgeGroupInput;
use ChurchCRM\model\ChurchCRM\DonationFundQuery;
use ChurchCRM\model\ChurchCRM\FinanceAuditQuery;
use ChurchCRM\model\ChurchCRM\Map\PledgeTableMap;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\Pledge;
use ChurchCRM\model\ChurchCRM\PledgeQuery;
use ChurchCRM\Plugin\Hook\HookManager;
use ChurchCRM\Plugin\Hooks;
use ChurchCRM\Utils\FiscalYearUtils;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;

/**
 * The one writer of pledge_plg rows, for office entry and the Member Portal.
 *
 * It needs no session: the acting person is passed in and recorded on every row
 * and in the finance audit log. A group's rows keep their ids when it is edited,
 * so one pledge has one history. Rules every caller shares:
 * - a pledge never carries a deposit;
 * - each row's amount is between 0.01 and MAX_AMOUNT (plg_amount is decimal(8,2));
 * - the fiscal year is the caller's, or the one the date falls in;
 * - a group key is never reused, so its audit history belongs to one group.
 *
 * Hooks fire after the commit: DONATION_RECEIVED once per new row and
 * GIFT_RECORDED once per new payment group.
 */
final class PledgeWriter
{
    public const MAX_AMOUNT = 999999.99;

    private FinanceAuditService $audit;

    public function __construct(private int $actorPersonId)
    {
        $this->audit = new FinanceAuditService();
    }

    public static function forCurrentUser(): self
    {
        return new self((int) AuthenticationManager::getCurrentUser()->getId());
    }

    /**
     * The family a person's gift is credited to: null for someone with no family
     * (person_per.per_fam_ID stores 0 for "none").
     */
    public static function familyOf(Person $person): ?int
    {
        $familyId = (int) $person->getFamId();

        return $familyId > 0 ? $familyId : null;
    }

    /**
     * @param bool $historical an imported gift: recorded and audited, but it fires no hooks
     */
    public function create(PledgeGroupInput $input, bool $historical = false): string
    {
        $this->validate($input);
        $this->resolveDonor($input);
        self::requireGiver($input);
        $con = $this->connection();

        /** @var Pledge[] $rows */
        $rows = [];
        $groupKey = $con->transaction(function () use ($input, $con, &$rows): string {
            $groupKey = $this->generateGroupKey($input, $con);
            foreach ($input->funds as $fund) {
                $rows[] = $this->insertRow($input, $fund, $groupKey, $con);
            }
            $this->audit->record(
                self::auditAction($input->type, 'create'),
                FinanceAuditService::ENTITY_PLEDGE_GROUP,
                $groupKey,
                null,
                array_map([FinanceAuditService::class, 'snapshotRow'], $rows),
                $this->actorPersonId,
                $con
            );

            return $groupKey;
        });

        if (!$historical) {
            $this->fireRecorded($rows);
            if ($input->type === Pledge::TYPE_PAYMENT) {
                HookManager::doAction(Hooks::GIFT_RECORDED, $groupKey, $rows);
            }
        }

        return $groupKey;
    }

    /**
     * Rewrites a group in place: a fund already in the group keeps its row, an
     * added fund gets a new row with the same key, a fund left out is deleted.
     *
     * @throws \InvalidArgumentException when the group does not exist
     * @throws \DomainException when a row of the group is on a closed deposit
     */
    public function replace(string $groupKey, PledgeGroupInput $input): void
    {
        $this->validate($input);
        $this->resolveDonor($input);
        $con = $this->connection();

        /** @var Pledge[] $added */
        $added = [];
        $con->transaction(function () use ($groupKey, $input, $con, &$added): void {
            $existing = PledgeQuery::create()->filterByGroupKey($groupKey)->orderById()->find($con);
            if ($existing->count() === 0) {
                throw new \InvalidArgumentException('Pledge group not found');
            }
            $onClosedDeposit = PledgeQuery::create()
                ->filterByGroupKey($groupKey)
                ->useDepositQuery()
                    ->filterByClosed(true)
                ->endUse()
                ->exists($con);
            if ($onClosedDeposit) {
                throw new \DomainException(gettext('Cannot edit a payment in a closed deposit'));
            }

            $before = array_map([FinanceAuditService::class, 'snapshotRow'], iterator_to_array($existing));
            if (!$input->personGiven) {
                $this->keepDonor($input, $existing->getFirst());
            }
            self::requireGiver($input);
            $byFund = [];
            foreach ($existing as $row) {
                if (isset($byFund[(int) $row->getFundId()])) {
                    $row->delete($con);
                    continue;
                }
                $byFund[(int) $row->getFundId()] = $row;
            }

            foreach ($input->funds as $fund) {
                $row = $byFund[$fund['fundId']] ?? null;
                if ($row === null) {
                    $added[] = $this->insertRow($input, $fund, $groupKey, $con);
                    continue;
                }
                $this->fillRow($row, $input, $fund)->save($con);
                unset($byFund[$fund['fundId']]);
            }
            foreach ($byFund as $removed) {
                $removed->delete($con);
            }

            $this->audit->record(
                self::auditAction($input->type, 'update'),
                FinanceAuditService::ENTITY_PLEDGE_GROUP,
                $groupKey,
                $before,
                $this->audit->snapshotGroup($groupKey, $con),
                $this->actorPersonId,
                $con
            );
        });

        $this->fireRecorded($added);
    }

    /**
     * @throws \InvalidArgumentException when the group does not exist
     */
    public function delete(string $groupKey): void
    {
        $con = $this->connection();
        $con->transaction(function () use ($groupKey, $con): void {
            $before = $this->audit->snapshotGroup($groupKey, $con);
            if ($before === []) {
                throw new \InvalidArgumentException('Pledge group not found');
            }
            PledgeQuery::create()->filterByGroupKey($groupKey)->delete($con);
            $this->audit->record(
                self::auditAction((string) $before[0]['type'], 'delete'),
                FinanceAuditService::ENTITY_PLEDGE_GROUP,
                $groupKey,
                $before,
                null,
                $this->actorPersonId,
                $con
            );
        });
    }

    /**
     * @throws \UnexpectedValueException with a message for the user
     */
    private function validate(PledgeGroupInput $input): void
    {
        if (!in_array($input->type, [Pledge::TYPE_PLEDGE, Pledge::TYPE_PAYMENT], true)) {
            throw new \UnexpectedValueException(gettext("Type must be 'Pledge' or 'Payment'"));
        }
        if ($input->type === Pledge::TYPE_PLEDGE && $input->depositId !== null) {
            throw new \UnexpectedValueException(gettext('A pledge cannot be added to a deposit.'));
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $input->date);
        if ($date === false || $date->format('Y-m-d') !== $input->date) {
            throw new \UnexpectedValueException(gettext('Invalid Date'));
        }
        if ($input->funds === []) {
            throw new \UnexpectedValueException(gettext('At least one fund must have a non-zero amount.'));
        }
        $fundIds = array_unique(array_column($input->funds, 'fundId'));
        if (DonationFundQuery::create()->filterById($fundIds)->count() !== count($fundIds)) {
            throw new \UnexpectedValueException(gettext('Must select a valid fund'));
        }
        foreach ($input->funds as $fund) {
            if ($fund['amount'] < 0.01 || $fund['amount'] > self::MAX_AMOUNT) {
                throw new \UnexpectedValueException(sprintf(gettext('Each amount must be between %s and %s.'), '0.01', number_format(self::MAX_AMOUNT, 2)));
            }
        }
    }

    /**
     * A pledge is a promise someone made: with no family or person, nothing can be followed up.
     *
     * @throws \UnexpectedValueException
     */
    private static function requireGiver(PledgeGroupInput $input): void
    {
        if ($input->type === Pledge::TYPE_PLEDGE && $input->familyId === null && $input->personId === null) {
            throw new \UnexpectedValueException(gettext('Choose who made this pledge.'));
        }
    }

    /**
     * A chosen person brings their family; a family sent with them must be that family.
     *
     * @throws \UnexpectedValueException
     */
    private function resolveDonor(PledgeGroupInput $input): void
    {
        if (!$input->personGiven || $input->personId === null) {
            $input->personId = null;

            return;
        }
        $person = PersonQuery::create()->findPk($input->personId);
        if ($person === null) {
            throw new \UnexpectedValueException(gettext('Person not found'));
        }
        $family = self::familyOf($person);
        if ($input->familyId !== null && $input->familyId !== $family) {
            throw new \UnexpectedValueException(gettext('The person giving is not in that family.'));
        }
        $input->familyId = $family;
    }

    /**
     * An edit that does not say who gave keeps the person, so fixing a check
     * number never turns a person's gift into a family or anonymous one.
     *
     * @throws \UnexpectedValueException when the edit moves a person's gift to another family
     */
    private function keepDonor(PledgeGroupInput $input, Pledge $current): void
    {
        $input->personId = $current->getPerId() === null ? null : (int) $current->getPerId();
        if ($input->personId === null) {
            return;
        }
        $currentFamily = $current->getFamId() === null ? null : (int) $current->getFamId();
        $input->familyId ??= $currentFamily;
        if ($input->familyId !== $currentFamily) {
            throw new \UnexpectedValueException(gettext('This gift is credited to a person. Change who gave it to move it to another family.'));
        }
    }

    /**
     * @param array{fundId: int, amount: float, nonDeductible: float, comment: string, installmentAmount: ?float} $fund
     */
    private function insertRow(PledgeGroupInput $input, array $fund, string $groupKey, ConnectionInterface $con): Pledge
    {
        $row = new Pledge();
        $row->setGroupKey($groupKey);
        $this->fillRow($row, $input, $fund)->save($con);

        return $row;
    }

    /**
     * @param array{fundId: int, amount: float, nonDeductible: float, comment: string, installmentAmount: ?float} $fund
     */
    private function fillRow(Pledge $row, PledgeGroupInput $input, array $fund): Pledge
    {
        return $row
            ->setPledgeOrPayment($input->type)
            ->setFamId($input->familyId)
            ->setPerId($input->personId)
            ->setFyId($input->fyId ?? FiscalYearUtils::getFiscalYearIdForDate($input->date))
            ->setDate($input->date)
            ->setFundId($fund['fundId'])
            ->setAmount($fund['amount'])
            ->setNondeductible($fund['nonDeductible'])
            ->setComment($fund['comment'])
            ->setMethod($input->method)
            ->setSchedule($input->schedule)
            ->setCheckNo($input->checkNo)
            ->setScanString($input->scanString)
            ->setAutId($input->autId ?? 0)
            ->setDepId($input->type === Pledge::TYPE_PLEDGE ? null : $input->depositId)
            ->setInstallmentAmount($input->firstInstallment === null ? null : $fund['installmentAmount'])
            ->setFirstInstallment($input->firstInstallment)
            ->setLastInstallment($input->lastInstallment)
            ->setDateLastEdited(date('Y-m-d'))
            ->setEditedBy($this->actorPersonId);
    }

    /**
     * method|n|family|fund|date with the lowest n that no row and no audit entry uses:
     * delete and edit act on every row with the key, and its history must belong to one group.
     */
    private function generateGroupKey(PledgeGroupInput $input, ConnectionInterface $con): string
    {
        $prefix = match ($input->method) {
            'CHECK'      => $input->checkNo ?? 'check',
            'BANKDRAFT'  => $input->autId !== null ? (string) $input->autId : 'draft',
            'CREDITCARD' => $input->autId !== null ? (string) $input->autId : 'credit',
            default      => 'cash',
        };
        $family = $input->familyId === null ? '' : (string) $input->familyId;
        $fund = (string) $input->funds[0]['fundId'];

        // Concurrent creations for one fund queue on its row, and the locking reads
        // below see what the one before committed, so no two groups share a key.
        DonationFundQuery::create()->filterById((int) $fund)->lockForUpdate()->findOne($con);
        $n = 0;
        do {
            $groupKey = implode('|', [$prefix, $n++, $family, $fund, $input->date]);
        } while (
            PledgeQuery::create()->filterByGroupKey($groupKey)->lockForUpdate()->exists($con)
            || FinanceAuditQuery::create()
                ->filterByEntityType(FinanceAuditService::ENTITY_PLEDGE_GROUP)
                ->filterByEntityId($groupKey)
                ->lockForUpdate()
                ->exists($con)
        );

        return $groupKey;
    }

    /**
     * @param Pledge[] $rows
     */
    private function fireRecorded(array $rows): void
    {
        foreach ($rows as $row) {
            HookManager::doAction(Hooks::DONATION_RECEIVED, $row);
        }
    }

    private static function auditAction(string $type, string $verb): string
    {
        return strtolower($type) . '.' . $verb;
    }

    private function connection(): ConnectionInterface
    {
        return Propel::getWriteConnection(PledgeTableMap::DATABASE_NAME);
    }
}
