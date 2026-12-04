<?php

namespace ChurchCRM\Portal\Permissions\Rules;

use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\Portal\Permissions\BulkPortalRule;
use ChurchCRM\Portal\Permissions\CorePortalCapabilities;
use ChurchCRM\Portal\Permissions\PortalRuleGrant;
use ChurchCRM\Authorization\Scope;
use Propel\Runtime\ActiveQuery\Criteria;

/**
 * Head of household (Giving RFC 0004 A41): anyone in `Family::getHeadPeople()`
 * sees and pledges for the household. Deliberately not the adult-of-the-family
 * rule: a spouse sees only what is credited to them (D3).
 */
final class HeadOfHouseholdRule implements BulkPortalRule
{
    public const KEY = 'core.head-of-household';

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
        foreach (array_chunk($personIds, 1000) as $chunk) {
            $familyIds = PersonQuery::create()->filterById($chunk, Criteria::IN)->filterByFamId(0, Criteria::GREATER_THAN)
                ->select(['FamId'])->distinct()->find()->getData();
            $wanted = array_flip(array_map('intval', $chunk));
            foreach (FamilyQuery::create()->filterById($familyIds, Criteria::IN)->find() as $family) {
                foreach ($family->getHeadPeople() as $head) {
                    if (isset($wanted[(int) $head->getId()])) {
                        yield (int) $head->getId() => self::grant((int) $family->getId());
                    }
                }
            }
        }
    }

    private static function grant(int $familyId): PortalRuleGrant
    {
        return new PortalRuleGrant(CorePortalCapabilities::GIVING_HOUSEHOLD, Scope::family($familyId), gettext('Head of Household'));
    }
}
