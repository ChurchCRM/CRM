<?php

namespace ChurchCRM\Service;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use Propel\Runtime\ActiveQuery\Criteria;

/**
 * Finds who gave a pledge or payment: families by name or envelope number, and, when gifts
 * can be credited to a person (bFinanceShowGivenBy), living people by name with their family; a deactivated family is marked Inactive.
 */
final class GiverSearchService
{
    private const LIMIT = 15;

    /**
     * @return array<int, array{type: string, familyId: ?int, personId: ?int, text: string}>
     */
    public function search(string $query): array
    {
        $query = trim($query);
        if ($query === '') {
            return [];
        }

        return [...$this->families($query), ...$this->people($query)];
    }

    /**
     * @return array<int, array{type: string, familyId: ?int, personId: ?int, text: string}>
     */
    private function families(string $query): array
    {
        $families = FamilyQuery::create()->filterByName('%' . $query . '%', Criteria::LIKE);
        $byEnvelope = ctype_digit($query) && SystemConfig::getBooleanValue('bUseDonationEnvelopes');
        if ($byEnvelope) {
            $families->_or()->filterByEnvelope((int) $query);
        }

        $results = [];
        foreach ($families->orderByName()->limit(self::LIMIT)->find() as $family) {
            $text = $family->toSearchArray()['displayName'];
            if ($byEnvelope && $family->getEnvelope()) {
                $text .= ' (' . gettext('Envelope') . ' #' . $family->getEnvelope() . ')';
            }
            if (!$family->isActive()) {
                $text .= ' (' . gettext('Inactive') . ')';
            }
            $results[] = ['type' => 'family', 'familyId' => (int) $family->getId(), 'personId' => null, 'text' => $text];
        }

        return $results;
    }

    /**
     * @return array<int, array{type: string, familyId: ?int, personId: ?int, text: string}>
     */
    private function people(string $query): array
    {
        if (!SystemConfig::getBooleanValue('bFinanceShowGivenBy') || mb_strlen($query) < 2) {
            return [];
        }

        $like = '%' . $query . '%';
        $people = PersonQuery::create()
            ->condition('first', 'Person.FirstName LIKE ?', $like)
            ->condition('last', 'Person.LastName LIKE ?', $like)
            ->condition('full', "CONCAT(Person.FirstName, ' ', Person.LastName) LIKE ?", $like)
            ->where(['first', 'last', 'full'], Criteria::LOGICAL_OR)
            ->filterByLiving()
            ->leftJoinWithFamily()
            ->orderByLastName()
            ->orderByFirstName()
            ->limit(self::LIMIT)
            ->find();

        $results = [];
        foreach ($people as $person) {
            $family = empty($person->getFamId()) ? null : $person->getFamily();
            $results[] = [
                'type'     => 'person',
                'familyId' => $family === null ? null : (int) $family->getId(),
                'personId' => (int) $person->getId(),
                'text'     => $family === null ? $person->getFullName() : $person->getFullName() . ' (' . $family->getName() . ($family->isActive() ? '' : ', ' . gettext('Inactive')) . ')',
            ];
        }

        return $results;
    }
}
