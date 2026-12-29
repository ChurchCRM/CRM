<?php

namespace ChurchCRM\Service;

use ChurchCRM\model\ChurchCRM\FamilyQuery;

class EnvelopeReportService
{
    /**
     * Envelope assignments in the Envelope Manager's order.
     *
     * The family set and the name order are the manager's own (EnvelopeService::
     * holderRows()): a classification limits the list, and the name sort is the
     * manager's label order. The envelope sort is numeric by envelope number.
     * The printed family text stays the salutation. Person rows use the manager's
     * person label. With person envelopes off, or with the families list, the
     * report is families only.
     *
     * @return list<array{envelope: int, family: string}>
     */
    public static function assignments(int $classificationId = 0, string $sortBy = 'envelope', string $show = 'families'): array
    {
        if (!EnvelopeService::personEnvelopesEnabled() || ($show !== 'people' && $show !== 'everyone')) {
            $show = 'families';
        }

        $holders = EnvelopeService::holderRows($classificationId, $show);
        $familyIds = [];
        foreach ($holders as $holder) {
            if ($holder['kind'] === 'family' && $holder['envelope'] > 0) {
                $familyIds[] = $holder['id'];
            }
        }

        $salutations = [];
        if ($familyIds !== []) {
            foreach (FamilyQuery::create()->filterById($familyIds)->find() as $family) {
                $salutations[(int) $family->getId()] = (string) $family->getSalutation();
            }
        }

        $rows = [];
        foreach ($holders as $holder) {
            if ($holder['envelope'] <= 0) {
                continue;
            }
            if ($holder['kind'] === 'family') {
                if (!isset($salutations[$holder['id']])) {
                    continue;
                }
                $rows[] = ['envelope' => $holder['envelope'], 'family' => $salutations[$holder['id']]];
                continue;
            }
            $rows[] = ['envelope' => $holder['envelope'], 'family' => $holder['label']];
        }

        if ($sortBy !== 'name') {
            usort($rows, static fn (array $a, array $b): int => $a['envelope'] <=> $b['envelope']);
        }

        return $rows;
    }
}
