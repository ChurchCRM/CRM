<?php

namespace ChurchCRM\Service;

use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\Pledge;
use ChurchCRM\model\ChurchCRM\PledgeQuery;
use ChurchCRM\Portal\Permissions\CorePortalCapabilities;
use ChurchCRM\Portal\Permissions\PortalAuthorizationService;

/**
 * Which pledges and gifts a member sees (D3, A10): a head of household sees
 * everything recorded to the family and everything credited to them; anyone
 * else, a spouse included, sees only what is credited to them.
 */
final class GivingScope
{
    private function __construct(
        public readonly int $personId,
        public readonly ?int $familyId,
        public readonly bool $household,
    ) {
    }

    public static function forPerson(Person $person): self
    {
        $familyId = PledgeWriter::familyOf($person);
        $household = $familyId !== null && self::isHeadOfHousehold($person, $person->getFamily());

        return new self((int) $person->getId(), $familyId, $household);
    }

    /**
     * The scope for the Member Portal: household rights come from the
     * `portal.giving.household` grant on the person's family (A41), so the portal
     * and its permissions page agree on who may see the household's giving.
     */
    public static function forPortal(Person $person): self
    {
        $familyId = PledgeWriter::familyOf($person);
        $household = $familyId !== null && in_array(
            $familyId,
            (new PortalAuthorizationService())->scopeIdsForPerson((int) $person->getId(), CorePortalCapabilities::GIVING_HOUSEHOLD),
            true
        );

        return new self((int) $person->getId(), $familyId, $household);
    }

    public static function isHeadOfHousehold(Person $person, ?Family $family): bool
    {
        if ($family === null) {
            return false;
        }
        foreach ($family->getHeadPeople() as $head) {
            if ((int) $head->getId() === (int) $person->getId()) {
                return true;
            }
        }

        return false;
    }

    public function filter(PledgeQuery $query): PledgeQuery
    {
        if ($this->household) {
            return $query->filterByFamId($this->familyId)->_or()->filterByPerId($this->personId);
        }

        return $query->filterByPerId($this->personId);
    }

    public function canSee(Pledge $row): bool
    {
        if ((int) $row->getPerId() === $this->personId) {
            return true;
        }

        return $this->household && $row->getFamId() !== null && (int) $row->getFamId() === $this->familyId;
    }
}
