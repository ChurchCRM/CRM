<?php

namespace ChurchCRM\Service;

use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\FamilyRelationship;
use ChurchCRM\model\ChurchCRM\FamilyRelationshipQuery;
use Propel\Runtime\Exception\PropelException;

/**
 * Links between two separate family records. Each pair is one row, stored with
 * the lower family ID first; its type names the second family as seen from the
 * first, and the other side reads the reverse type (parent / child).
 */
class FamilyRelationshipService
{
    private const array REVERSE_TYPES = [
        'parent'             => 'child',
        'child'              => 'parent',
        'sibling'            => 'sibling',
        'extended'           => 'extended',
        'previous_household' => 'new_household',
        'new_household'      => 'previous_household',
        'other'              => 'other',
    ];

    public static function reverseType(string $type): string
    {
        return self::REVERSE_TYPES[$type] ?? $type;
    }

    /**
     * @return array<string, string> type => label naming the related family
     */
    public static function getTypeLabels(): array
    {
        return [
            'parent'             => gettext('Parent Family'),
            'child'              => gettext('Child Family'),
            'sibling'            => gettext('Sibling Family'),
            'extended'           => gettext('Extended Family'),
            'previous_household' => gettext('Previous Household'),
            'new_household'      => gettext('New Household'),
            'other'              => gettext('Other'),
        ];
    }

    /**
     * Families linked to $familyId, sorted by name, each with the type of the
     * related family as seen from $familyId.
     *
     * @return list<array{id: int, familyId: int, familyName: string, type: string, typeLabel: string, active: bool, uri: string}>
     */
    public function getRelatedFamilies(int $familyId): array
    {
        $labels = self::getTypeLabels();
        $related = [];

        $rows = FamilyRelationshipQuery::create()
            ->filterByFamilyId($familyId)
            ->_or()
            ->filterByRelatedFamilyId($familyId)
            ->find();

        foreach ($rows as $row) {
            $isFirst = (int) $row->getFamilyId() === $familyId;
            $family = $isFirst ? $row->getRelatedFamily() : $row->getFamily();
            $type = $isFirst ? $row->getType() : (self::REVERSE_TYPES[$row->getType()] ?? 'other');
            $related[] = [
                'id'         => (int) $row->getId(),
                'familyId'   => (int) $family->getId(),
                'familyName' => (string) $family->getName(),
                'type'       => $type,
                'typeLabel'  => $labels[$type] ?? $labels['other'],
                'active'     => $family->isActive(),
                'uri'        => $family->getViewURI(),
            ];
        }

        usort($related, static fn (array $a, array $b): int => strcasecmp($a['familyName'], $b['familyName']) ?: $a['familyId'] <=> $b['familyId']);

        return $related;
    }

    /**
     * Links $relatedFamilyId to $familyId, where $type names the related family
     * as seen from $familyId.
     *
     * @throws \InvalidArgumentException a family linked to itself, or an unknown type
     * @throws \OutOfBoundsException     the related family does not exist
     * @throws \DomainException          the two families are already linked
     */
    public function link(Family $family, int $relatedFamilyId, string $type): FamilyRelationship
    {
        $familyId = (int) $family->getId();
        if (!array_key_exists($type, self::REVERSE_TYPES)) {
            throw new \InvalidArgumentException(gettext('Unknown relationship type'));
        }
        if ($relatedFamilyId === $familyId) {
            throw new \InvalidArgumentException(gettext('A family cannot be related to itself'));
        }
        if (FamilyQuery::create()->findPk($relatedFamilyId) === null) {
            throw new \OutOfBoundsException(gettext('Related family not found'));
        }

        [$firstId, $secondId, $storedType] = $familyId < $relatedFamilyId
            ? [$familyId, $relatedFamilyId, $type]
            : [$relatedFamilyId, $familyId, self::REVERSE_TYPES[$type]];

        if ($this->findPair($firstId, $secondId) !== null) {
            throw new \DomainException(gettext('These families are already related'));
        }

        $relationship = new FamilyRelationship();
        $relationship->setFamilyId($firstId);
        $relationship->setRelatedFamilyId($secondId);
        $relationship->setType($storedType);
        try {
            $relationship->save();
        } catch (PropelException $e) {
            if ($this->findPair($firstId, $secondId) !== null) {
                throw new \DomainException(gettext('These families are already related'), 0, $e);
            }
            throw $e;
        }

        return $relationship;
    }

    /**
     * Removes link $relationshipId when $familyId is one of its two families.
     * Returns false when no such link exists for that family.
     */
    public function unlink(int $familyId, int $relationshipId): bool
    {
        $relationship = FamilyRelationshipQuery::create()->findPk($relationshipId);
        if ($relationship === null) {
            return false;
        }
        if ((int) $relationship->getFamilyId() !== $familyId && (int) $relationship->getRelatedFamilyId() !== $familyId) {
            return false;
        }
        $relationship->delete();

        return true;
    }

    private function findPair(int $firstId, int $secondId): ?FamilyRelationship
    {
        return FamilyRelationshipQuery::create()
            ->filterByFamilyId($firstId)
            ->filterByRelatedFamilyId($secondId)
            ->findOne();
    }
}
