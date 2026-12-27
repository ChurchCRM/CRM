<?php

namespace ChurchCRM\Portal\Permissions\Rules;

use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\Portal\Permissions\BulkPortalRule;
use ChurchCRM\Portal\Permissions\CorePortalCapabilities;
use ChurchCRM\Portal\Permissions\PortalRuleGrant;
use ChurchCRM\Authorization\Scope;
use ChurchCRM\dto\SystemConfig;
use Propel\Runtime\ActiveQuery\Criteria;

/**
 * Head of household (Giving RFC 0004 A41): anyone in `Family::getHeadPeople()`
 * sees and pledges for the household. Deliberately not the adult-of-the-family
 * rule: a spouse sees only what is credited to them (D3).
 */
final class HeadOfHouseholdRule implements BulkPortalRule
{
    public const string KEY = 'core.head-of-household';

    public function getKey(): string
    {
        return self::KEY;
    }

    public function grantsFor(Person $person): iterable
    {
        $family = $person->getFamily();
        if ($family === null) {
            return;
        }
        foreach ($family->getHeadPeople() as $head) {
            if ((int) $head->getId() === (int) $person->getId()) {
                yield self::grant((int) $family->getId());

                return;
            }
        }
    }

    public function getSourceName(): string
    {
        return gettext('Head of Household');
    }

    public function getCapabilityKeys(): array
    {
        return [CorePortalCapabilities::GIVING_HOUSEHOLD];
    }

    public function grantsForPeople(array $personIds): iterable
    {
        $headRoles = array_map(intval(...), array_filter(explode(',', SystemConfig::getValue('sDirRoleHead')), is_numeric(...)));
        if ($headRoles === []) {
            return;
        }
        foreach (array_chunk($personIds, 1000) as $chunk) {
            $heads = PersonQuery::create()
                ->filterById($chunk, Criteria::IN)
                ->filterByFamId(0, Criteria::GREATER_THAN)
                ->filterByFmrId($headRoles, Criteria::IN)
                ->select(['Id', 'FamId'])
                ->find();
            foreach ($heads as $head) {
                yield (int) $head['Id'] => self::grant((int) $head['FamId']);
            }
        }
    }

    private static function grant(int $familyId): PortalRuleGrant
    {
        return new PortalRuleGrant(CorePortalCapabilities::GIVING_HOUSEHOLD, Scope::family($familyId), gettext('Head of Household'));
    }
}
