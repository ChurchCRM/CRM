<?php

namespace ChurchCRM\Portal\Permissions\Rules;

use ChurchCRM\model\ChurchCRM\ExpenseCategoryQuery;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\Portal\Permissions\BulkPortalRule;
use ChurchCRM\Portal\Permissions\CorePortalCapabilities;
use ChurchCRM\Portal\Permissions\PortalRuleGrant;
use Propel\Runtime\ActiveQuery\Criteria;

/** The person an active expense category names as its approver. */
final class ExpenseApproverRule implements BulkPortalRule
{
    public const string KEY = 'core.expense-approvers';

    public function getKey(): string
    {
        return self::KEY;
    }

    public function grantsFor(Person $person): iterable
    {
        foreach ($this->approvers([(int) $person->getId()]) as $id) {
            yield self::grant();
        }
    }

    public function getSourceName(): string
    {
        return gettext('Expense category approvers');
    }

    public function getCapabilityKeys(): array
    {
        return [CorePortalCapabilities::EXPENSES_APPROVE];
    }

    public function grantsForPeople(array $personIds): iterable
    {
        foreach (array_chunk($personIds, 1000) as $chunk) {
            foreach ($this->approvers($chunk) as $id) {
                yield $id => self::grant();
            }
        }
    }

    /**
     * @param int[] $personIds
     *
     * @return int[] those who approve an active category and can still decide
     */
    private function approvers(array $personIds): array
    {
        $named = ExpenseCategoryQuery::create()
            ->filterByActive(true)
            ->filterByApproverId($personIds, Criteria::IN)
            ->select(['ApproverId'])
            ->distinct()
            ->find()
            ->toArray();
        if ($named === []) {
            return [];
        }

        return array_map(intval(...), PersonQuery::create()
            ->filterById($named, Criteria::IN)
            ->filterByDateDeactivated(null, Criteria::ISNULL)
            ->filterByDateDeceased(null, Criteria::ISNULL)
            ->select(['Id'])
            ->find()
            ->toArray());
    }

    private static function grant(): PortalRuleGrant
    {
        return new PortalRuleGrant(CorePortalCapabilities::EXPENSES_APPROVE, null, gettext('Expense category approvers'));
    }
}
