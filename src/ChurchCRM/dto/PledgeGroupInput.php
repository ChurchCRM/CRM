<?php

namespace ChurchCRM\dto;

use ChurchCRM\model\ChurchCRM\Pledge;

/**
 * One pledge or payment group as a writer receives it: the fields shared by
 * every row, and one entry per fund with a non-zero amount.
 *
 * Who gave it: $personGiven says whether the caller chose. When it did, a
 * personId credits that person (the family follows from them), a familyId
 * alone credits the family as a whole, and neither is anonymous. When it did
 * not, a new group is credited to the family alone and an edited group keeps
 * each row's person (#9313, F8). $familyGiven says whether the caller sent a
 * family at all: an edit without one keeps the recorded family.
 */
final class PledgeGroupInput
{
    /**
     * @param array<int, array{fundId: int, amount: float, nonDeductible: float, comment: string, installmentAmount: ?float, rowId?: ?int}> $funds
     *        rowId is the saved row an allocation edits, 0 for a new allocation, null when the client sends no ids
     * @param ?string $firstInstallment set with $lastInstallment when the amounts were entered per installment
     */
    public function __construct(
        public string $type,
        public ?int $familyId,
        public string $date,
        public array $funds,
        public ?int $fyId = null,
        public ?string $method = null,
        public ?string $schedule = null,
        public ?string $checkNo = null,
        public ?string $scanString = null,
        public ?int $autId = null,
        public ?int $depositId = null,
        public ?string $firstInstallment = null,
        public ?string $lastInstallment = null,
        public ?int $personId = null,
        public bool $personGiven = false,
        public bool $familyGiven = true,
        public ?int $importBatchId = null,
        public ?string $transferReference = null,
    ) {
    }

    /**
     * The office editor's payload (POST /api/payments/pledges, PUT /api/payments/{groupKey})
     * with FundSplit already decoded to a list of objects.
     */
    public static function fromPayload(object $payment): self
    {
        $funds = [];
        $installmentBasis = ($payment->amountBasis ?? 'total') === 'installment';
        foreach ($payment->FundSplit ?? [] as $fund) {
            if ((float) ($fund->Amount ?? 0) <= 0) {
                continue;
            }
            $funds[] = [
                'fundId'        => (int) $fund->FundID,
                'amount'        => (float) $fund->Amount,
                'nonDeductible' => (float) ($fund->NonDeductible ?? 0),
                'comment'       => (string) ($fund->Comment ?? ''),
                'installmentAmount' => $installmentBasis && isset($fund->InstallmentAmount) ? (float) $fund->InstallmentAmount : null,
                'rowId'         => property_exists($fund, 'Id') ? max(0, (int) $fund->Id) : null,
            ];
        }

        return new self(
            type: (string) ($payment->type ?? Pledge::TYPE_PLEDGE),
            familyId: empty($payment->FamilyID) ? null : (int) $payment->FamilyID,
            date: (string) ($payment->Date ?? ''),
            funds: $funds,
            fyId: ($payment->FYID ?? '') === '' ? null : (int) $payment->FYID,
            method: empty($payment->iMethod) ? null : strtoupper((string) $payment->iMethod),
            schedule: empty($payment->schedule) ? null : (string) $payment->schedule,
            checkNo: empty($payment->iCheckNo) ? null : (string) $payment->iCheckNo,
            scanString: empty($payment->tScanString) ? null : (string) $payment->tScanString,
            autId: empty($payment->iAutID) ? null : (int) $payment->iAutID,
            depositId: empty($payment->DepositID) ? null : (int) $payment->DepositID,
            firstInstallment: $installmentBasis ? (string) $payment->firstInstallment : null,
            lastInstallment: $installmentBasis ? (string) $payment->lastInstallment : null,
            personId: empty($payment->PersonID) ? null : (int) $payment->PersonID,
            personGiven: property_exists($payment, 'PersonID'),
            familyGiven: property_exists($payment, 'FamilyID'),
            transferReference: isset($payment->transferReference) ? trim((string) $payment->transferReference) : null,
        );
    }
}
