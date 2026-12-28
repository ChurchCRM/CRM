<?php

namespace ChurchCRM\Service;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use Propel\Runtime\ActiveQuery\Criteria;

/**
 * Finds who gave a pledge or payment: families by name or envelope number, and, when gifts
 * can be credited to a person (bFinanceShowGivenBy), living people by name with their family.
 * When person envelopes are enabled, a person's envelope number finds that person too.
 * A deactivated family is marked Inactive.
 */
final class GiverSearchService
{
    public const int LIMIT = 15;

    /**
     * @return array<int, array{type: string, familyId: ?int, personId: ?int, text: string, envelopeMatch: bool}>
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
     * @return array<int, array{type: string, familyId: ?int, personId: ?int, text: string, envelopeMatch: bool}>
     */
    private function families(string $query): array
    {
        $byEnvelope = ctype_digit($query) && (int) $query > 0
            && SystemConfig::getBooleanValue('bUseDonationEnvelopes');

        $matched = [];
        if ($byEnvelope) {
            foreach (FamilyQuery::create()
                ->filterByEnvelope((int) $query)
                ->orderByName()
                ->limit(self::LIMIT)
                ->find() as $family) {
                $matched[(int) $family->getId()] = $family;
            }
        }

        $remaining = self::LIMIT - count($matched);
        if ($remaining > 0) {
            $families = FamilyQuery::create()
                ->filterByName('%' . $query . '%', Criteria::LIKE);
            if ($matched !== []) {
                $families->filterById(array_keys($matched), Criteria::NOT_IN);
            }
            foreach ($families->orderByName()->limit($remaining)->find() as $family) {
                $matched[(int) $family->getId()] = $family;
            }
        }

        $results = [];
        foreach ($matched as $family) {
            $text = $family->toSearchArray()['displayName'];
            if ($byEnvelope && $family->getEnvelope()) {
                $text .= ' (' . gettext('Envelope') . ' #' . $family->getEnvelope() . ')';
            }
            if (!$family->isActive()) {
                $text .= ' (' . gettext('Inactive') . ')';
            }
            $results[] = [
                'type' => 'family',
                'familyId' => (int) $family->getId(),
                'personId' => null,
                'text' => $text,
                'envelopeMatch' => $byEnvelope && (int) $query > 0 && (int) $family->getEnvelope() === (int) $query,
            ];
        }

        return $results;
    }

    /**
     * @return array<int, array{type: string, familyId: ?int, personId: ?int, text: string, envelopeMatch: bool}>
     */
    private function people(string $query): array
    {
        if (!SystemConfig::getBooleanValue('bFinanceShowGivenBy')) {
            return [];
        }

        $byEnvelope = EnvelopeService::personEnvelopesEnabled() && ctype_digit($query) && (int) $query > 0;
        if (!$byEnvelope && mb_strlen($query) < 2) {
            return [];
        }

        $matched = [];
        if ($byEnvelope) {
            foreach (PersonQuery::create()
                ->filterByEnvelope((int) $query)
                ->filterByLiving()
                ->leftJoinWithFamily()
                ->orderByLastName()
                ->orderByFirstName()
                ->limit(self::LIMIT)
                ->find() as $person) {
                $matched[(int) $person->getId()] = $person;
            }
        }

        $remaining = self::remainingPeopleLimit(count($matched));
        if (mb_strlen($query) >= 2 && $remaining > 0 && self::nameSearchTokens($query) !== []) {
            foreach (self::peopleNameQuery($query, array_keys($matched), $remaining)->find() as $person) {
                $matched[(int) $person->getId()] = $person;
            }
        }

        $results = [];
        foreach ($matched as $person) {
            $family = empty($person->getFamId()) ? null : $person->getFamily();
            $text = $family === null
                ? $person->getFullName()
                : $person->getFullName() . ' (' . $family->getName() . ($family->isActive() ? '' : ', ' . gettext('Inactive')) . ')';
            if ($byEnvelope && (int) ($person->getEnvelope() ?? 0) > 0) {
                $text .= ' (' . gettext('Envelope') . ' #' . $person->getEnvelope() . ')';
            }
            $results[] = [
                'type'     => 'person',
                'familyId' => $family === null ? null : (int) $family->getId(),
                'personId' => (int) $person->getId(),
                'text'     => $text,
                'envelopeMatch' => $byEnvelope && (int) $person->getEnvelope() === (int) $query,
            ];
        }

        return $results;
    }

    /** @return list<string> */
    public static function nameSearchTokens(string $query): array
    {
        return preg_split('/\s+/u', trim($query), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    public static function remainingPeopleLimit(int $envelopeMatches): int
    {
        return max(0, self::LIMIT - $envelopeMatches);
    }

    /**
     * @param list<int> $excludeIds
     */
    public static function peopleNameQuery(string $query, array $excludeIds, int $limit): PersonQuery
    {
        $people = PersonQuery::create()
            ->filterByLiving()
            ->leftJoinWithFamily()
            ->orderByLastName()
            ->orderByFirstName()
            ->limit($limit);
        if ($excludeIds !== []) {
            $people->filterById($excludeIds, Criteria::NOT_IN);
        }

        $tokens = self::nameSearchTokens($query);
        if ($tokens === []) {
            $people->filterById(0);

            return $people;
        }
        if (count($tokens) === 1) {
            $like = '%' . $tokens[0] . '%';
            $people->filterByFirstName($like, Criteria::LIKE)->_or()->filterByLastName($like, Criteria::LIKE);
        } else {
            $groups = [];
            foreach ($tokens as $index => $token) {
                $like = '%' . $token . '%';
                $people->addCond('first' . $index, 'Person.FirstName', $like, Criteria::LIKE);
                $people->addCond('last' . $index, 'Person.LastName', $like, Criteria::LIKE);
                $people->combine(['first' . $index, 'last' . $index], Criteria::LOGICAL_OR, 'word' . $index);
                $groups[] = 'word' . $index;
            }
            if ($groups !== []) {
                $people->combine($groups, Criteria::LOGICAL_AND, 'name');
                $people->where(['name']);
            }
        }

        return $people;
    }
}
