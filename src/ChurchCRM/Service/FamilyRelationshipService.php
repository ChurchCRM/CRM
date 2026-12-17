<?php

namespace ChurchCRM\Service;

use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\FamilyRelationship;
use ChurchCRM\model\ChurchCRM\FamilyRelationshipQuery;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Exception\PropelException;

/**
 * Links between two separate family records. Each pair is one row, stored with
 * the lower family ID first; its type names the second family as seen from the
 * first, and the other side reads the reverse type (parent / child).
 */
class FamilyRelationshipService
{
    private const REVERSE_TYPES = [
        'parent'             => 'child',
        'child'              => 'parent',
        'sibling'            => 'sibling',
        'extended'           => 'extended',
        'previous_household' => 'new_household',
        'new_household'      => 'previous_household',
        'other'              => 'other',
    ];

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
            $type = $isFirst ? $row->getType() : $this->reverseType((string) $row->getType());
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

    /**
     * How many links that name $fromFamilyId would be carried onto $toFamilyId.
     *
     * A link between the two families is not counted. A third family that
     * $toFamilyId is already linked to is not counted again.
     */
    public function countLinksToCarry(int $fromFamilyId, int $toFamilyId, ?ConnectionInterface $con = null): int
    {
        return count($this->classifyLinks($fromFamilyId, $toFamilyId, $con)['carry']);
    }

    /**
     * Carries links that name $fromFamilyId onto $toFamilyId and removes every
     * other link that names $fromFamilyId.
     *
     * A carried link keeps the type of the other family. A link between the
     * two families is removed. When $toFamilyId is already linked to the other
     * family, that link stays and the link from $fromFamilyId is removed.
     *
     * @return int links carried onto $toFamilyId
     */
    public function carryLinks(int $fromFamilyId, int $toFamilyId, ?ConnectionInterface $con = null): int
    {
        ['carry' => $carry, 'drop' => $drop] = $this->classifyLinks($fromFamilyId, $toFamilyId, $con);
        foreach ($drop as $row) {
            $row->delete($con);
        }
        foreach ($carry as $row) {
            $otherId = $this->otherFamilyId($row, $fromFamilyId);
            $typeOfOther = $this->typeAsSeenFrom($row, $fromFamilyId);
            // The old id must stop existing. A removal confirmation opened
            // against it would otherwise delete the link after it names the
            // family that was kept.
            $row->delete($con);
            $carried = new FamilyRelationship();
            $this->storeAsSeenFrom($carried, $toFamilyId, $otherId, $typeOfOther);
            $carried->save($con);
        }

        return count($carry);
    }

    private function findPair(int $firstId, int $secondId): ?FamilyRelationship
    {
        return FamilyRelationshipQuery::create()
            ->filterByFamilyId($firstId)
            ->filterByRelatedFamilyId($secondId)
            ->findOne();
    }

    /**
     * Splits links that name $fromFamilyId into those that move onto
     * $toFamilyId and those that are removed.
     *
     * Inside a transaction the split is the locking read. A plain read later
     * in that transaction still shows a link removed after the snapshot, and
     * treating that link as present would drop the other family's link to the
     * same household.
     *
     * @return array{carry: list<FamilyRelationship>, drop: list<FamilyRelationship>}
     */
    private function classifyLinks(int $fromFamilyId, int $toFamilyId, ?ConnectionInterface $con): array
    {
        $lock = $con !== null && $con->inTransaction();
        $locked = [];
        foreach ([min($fromFamilyId, $toFamilyId), max($fromFamilyId, $toFamilyId)] as $familyId) {
            if (!isset($locked[$familyId])) {
                $locked[$familyId] = $this->linksTouching($familyId, $con, $lock);
            }
        }

        $alreadyLinked = [];
        foreach ($locked[$toFamilyId] as $row) {
            $otherId = $this->otherFamilyId($row, $toFamilyId);
            if ($otherId !== $toFamilyId) {
                $alreadyLinked[$otherId] = true;
            }
        }

        $carry = [];
        $drop = [];
        foreach ($locked[$fromFamilyId] as $row) {
            $otherId = $this->otherFamilyId($row, $fromFamilyId);
            if ($otherId === $fromFamilyId || $otherId === $toFamilyId || isset($alreadyLinked[$otherId])) {
                $drop[] = $row;
                continue;
            }
            $alreadyLinked[$otherId] = true;
            $carry[] = $row;
        }

        return ['carry' => $carry, 'drop' => $drop];
    }

    /**
     * @return list<FamilyRelationship>
     */
    private function linksTouching(int $familyId, ?ConnectionInterface $con, bool $lock = false): array
    {
        $query = FamilyRelationshipQuery::create()
            ->filterByFamilyId($familyId)
            ->_or()
            ->filterByRelatedFamilyId($familyId)
            ->orderById();
        if ($lock) {
            $query->lockForUpdate();
        }

        $rows = [];
        foreach ($query->find($con) as $row) {
            $rows[] = $row;
        }

        return $rows;
    }

    private function otherFamilyId(FamilyRelationship $row, int $familyId): int
    {
        $firstId = (int) $row->getFamilyId();

        return $firstId === $familyId ? (int) $row->getRelatedFamilyId() : $firstId;
    }

    /** The related family's type as seen from $familyId. */
    private function typeAsSeenFrom(FamilyRelationship $row, int $familyId): string
    {
        $type = (string) $row->getType();

        return (int) $row->getFamilyId() === $familyId ? $type : $this->reverseType($type);
    }

    private function reverseType(string $type): string
    {
        return self::REVERSE_TYPES[$type] ?? 'other';
    }

    /**
     * Stores the pair with the lower family id first. $typeOfRight names
     * $rightId as seen from $leftId.
     */
    private function storeAsSeenFrom(FamilyRelationship $row, int $leftId, int $rightId, string $typeOfRight): void
    {
        if ($leftId < $rightId) {
            $row->setFamilyId($leftId);
            $row->setRelatedFamilyId($rightId);
            $row->setType($typeOfRight);

            return;
        }

        $row->setFamilyId($rightId);
        $row->setRelatedFamilyId($leftId);
        $row->setType($this->reverseType($typeOfRight));
    }
}
