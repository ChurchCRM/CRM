<?php

namespace ChurchCRM\model\ChurchCRM;

use ChurchCRM\model\ChurchCRM\Base\CanadianDonationReceipt as BaseCanadianDonationReceipt;
use ChurchCRM\model\ChurchCRM\Map\CanadianDonationReceiptTableMap as Map;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Exception\PropelException;

/**
 * One serial in the Canadian receipt register. A row changes only by being
 * issued (prepared → issued) or cancelled (prepared or issued → cancelled);
 * its serial, amounts, snapshot and retained PDF never change, and nothing
 * deletes it.
 */
class CanadianDonationReceipt extends BaseCanadianDonationReceipt
{
    public const STATE_PREPARED = 'prepared';
    public const STATE_ISSUED = 'issued';
    public const STATE_CANCELLED = 'cancelled';

    // Official bilingual stamps: printed as-is in every UI language, never translated.
    public const LABEL_CANCELLED = 'CANCELLED / ANNULÉ';
    public const LABEL_TITLE = 'Official Receipt / Reçu officiel';
    public const LABEL_TAX_PURPOSES = 'Official receipt for income tax purposes / Reçu officiel aux fins de l’impôt sur le revenu';
    public const LABEL_DRAFT = 'DRAFT — NOT AN OFFICIAL RECEIPT / ÉBAUCHE — PAS UN REÇU OFFICIEL';
    public const LABEL_REPLACES = 'This receipt replaces receipt No. %1$s / Ce reçu remplace le reçu n° %1$s';

    public const KIND_ANNUAL = 'annual';
    public const KIND_INDIVIDUAL = 'individual';

    public const ORIGIN_REGISTER = 'register';
    public const ORIGIN_IMPORTED = 'imported';

    private const array ISSUE_COLUMNS = [Map::COL_CDR_STATE, Map::COL_CDR_ISSUEDBY, Map::COL_CDR_ISSUEDAT, Map::COL_CDR_PDFREF, Map::COL_CDR_PDFSHA256, Map::COL_CDR_ACTIVEANNUALKEY];
    private const array CANCEL_COLUMNS = [Map::COL_CDR_STATE, Map::COL_CDR_CANCELLEDBY, Map::COL_CDR_CANCELLEDAT, Map::COL_CDR_CANCELREASON, Map::COL_CDR_ACTIVEANNUALKEY];

    public function preUpdate(?ConnectionInterface $con = null): bool
    {
        $stored = CanadianDonationReceiptQuery::create()->select(['State', 'PdfRef'])->findPk($this->getId(), $con);
        $from = (string) ($stored['State'] ?? '');
        $to = $this->getState();
        $modified = $this->getModifiedColumns();
        $allowed = match (true) {
            $from === self::STATE_PREPARED && $to === self::STATE_ISSUED => self::ISSUE_COLUMNS,
            $from !== self::STATE_CANCELLED && $to === self::STATE_CANCELLED => self::CANCEL_COLUMNS,
            default => [],
        };
        if ($allowed === [] || array_diff($modified, $allowed) !== [] || ($stored['PdfRef'] ?? null) !== null && in_array(Map::COL_CDR_PDFREF, $modified, true)) {
            throw new PropelException('A Canadian receipt can only be issued or cancelled; its serial, amounts, snapshot and retained PDF never change');
        }

        return true;
    }

    public function preDelete(?ConnectionInterface $con = null): bool
    {
        throw new PropelException('Canadian receipt register rows are never deleted');
    }

    public function isActive(): bool
    {
        return $this->getState() !== self::STATE_CANCELLED;
    }

    public function hasRetainedOriginal(): bool
    {
        return $this->getPdfRef() !== null && $this->getPdfSha256() !== null;
    }

    /** @return array<string, mixed> */
    public function getSnapshotData(): array
    {
        return json_decode($this->getSnapshot(), true, 512, JSON_THROW_ON_ERROR);
    }
}
