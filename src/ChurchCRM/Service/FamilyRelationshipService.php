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
     * True, false, or null when $value is not a boolean flag.
     * Accepts a boolean, 0, 1, or the words true and false.
     */
    public static function flagValue(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return match ($value) {
                0 => false,
                1 => true,
                default => null,
            };
        }
        if (!is_string($value)) {
            return null;
        }

        return match (strtolower(trim($value))) {
            '1', 'true' => true,
            '0', 'false' => false,
            default => null,
        };
    }

    /**
     * Families linked to $familyId, sorted by name, each with the type of the
     * related family as seen from $familyId.
     *
     * @return list<array{id: int, familyId: int, familyName: string, type: string, typeLabel: string, active: bool, uri: string, nextOfKin: bool}>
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
                'nextOfKin'  => $this->isNextOfKinFor($row, $familyId),
            ];
        }

        usort($related, static fn (array $a, array $b): int => strcasecmp($a['familyName'], $b['familyName']) ?: $a['familyId'] <=> $b['familyId']);

        return $related;
    }

    /**
     * Links $relatedFamilyId to $familyId, where $type names the related family
     * as seen from $familyId. $nextOfKin marks that related family as next of kin
     * for $familyId only.
     *
     * @throws \InvalidArgumentException a family linked to itself, or an unknown type
     * @throws \OutOfBoundsException     the related family does not exist
     * @throws \DomainException          the two families are already linked
     */
    public function link(Family $family, int $relatedFamilyId, string $type, bool $nextOfKin = false): FamilyRelationship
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
        $relationship->setNextOfKin(false);
        $relationship->setReverseNextOfKin(false);
        $this->applyNextOfKin($relationship, $familyId, $nextOfKin);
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

    /**
     * Sets whether $familyId treats the other family on link $relationshipId as next of kin.
     * The other family's own mark is left as it is. Returns false when that link is not on this family.
     */
    public function setNextOfKin(int $familyId, int $relationshipId, bool $nextOfKin): bool
    {
        $relationship = FamilyRelationshipQuery::create()->findPk($relationshipId);
        if ($relationship === null) {
            return false;
        }
        if ((int) $relationship->getFamilyId() !== $familyId && (int) $relationship->getRelatedFamilyId() !== $familyId) {
            return false;
        }
        $this->applyNextOfKin($relationship, $familyId, $nextOfKin);
        $relationship->save();

        return true;
    }

    /**
     * Whether $familyId has marked the other family on this link as next of kin.
     */
    public function isNextOfKinFor(FamilyRelationship $row, int $familyId): bool
    {
        if ((int) $row->getFamilyId() === $familyId) {
            return (bool) $row->getNextOfKin();
        }
        if ((int) $row->getRelatedFamilyId() === $familyId) {
            return (bool) $row->getReverseNextOfKin();
        }

        return false;
    }

    /**
     * Writes $familyId's next-of-kin mark onto the column that stores it.
     * The row's family ids must already be the ones the mark refers to.
     */
    public function applyNextOfKin(FamilyRelationship $row, int $familyId, bool $nextOfKin): void
    {
        if ((int) $row->getFamilyId() === $familyId) {
            $row->setNextOfKin($nextOfKin);

            return;
        }
        if ((int) $row->getRelatedFamilyId() === $familyId) {
            $row->setReverseNextOfKin($nextOfKin);
        }
    }

    private function findPair(int $firstId, int $secondId): ?FamilyRelationship
    {
        return FamilyRelationshipQuery::create()
            ->filterByFamilyId($firstId)
            ->filterByRelatedFamilyId($secondId)
            ->findOne();
    }
}
