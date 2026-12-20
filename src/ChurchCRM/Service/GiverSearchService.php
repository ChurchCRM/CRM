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

        if (mb_strlen($query) >= 2 && count($matched) < self::LIMIT) {
            $like = '%' . $query . '%';
            $people = PersonQuery::create()->filterByLiving()->leftJoinWithFamily()->orderByLastName()->orderByFirstName();
            if (!str_contains($query, ' ')) {
                $people->filterByFirstName($like, Criteria::LIKE)->_or()->filterByLastName($like, Criteria::LIKE);
            }
            foreach ($people->find() as $person) {
                $id = (int) $person->getId();
                if (!isset($matched[$id]) && self::personNameMatches((string) $person->getFirstName(), (string) $person->getLastName(), $query)) {
                    $matched[$id] = $person;
                }
                if (count($matched) >= self::LIMIT) {
                    break;
                }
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
            ];
        }

        return $results;
    }

    public static function personNameMatches(string $firstName, string $lastName, string $query): bool
    {
        return self::likeContains($firstName, $query)
            || self::likeContains($lastName, $query)
            || self::likeContains($firstName . ' ' . $lastName, $query);
    }

    private static function likeContains(string $haystack, string $needle): bool
    {
        $pattern = '';
        $length = mb_strlen($needle);
        for ($i = 0; $i < $length; $i++) {
            $char = mb_substr($needle, $i, 1);
            $pattern .= match ($char) {
                '%' => '.*',
                '_' => '.',
                default => preg_quote($char, '/'),
            };
        }

        return preg_match('/' . $pattern . '/iu', $haystack) === 1;
    }
}
