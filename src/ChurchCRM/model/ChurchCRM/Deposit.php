<?php

namespace ChurchCRM\model\ChurchCRM;

use ChurchCRM\data\CashDenominations;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\model\ChurchCRM\Base\Deposit as BaseDeposit;
use ChurchCRM\model\ChurchCRM\DepositQuery;
use ChurchCRM\model\ChurchCRM\Map\DonationFundTableMap;
use ChurchCRM\model\ChurchCRM\Map\PledgeTableMap;
use ChurchCRM\model\ChurchCRM\PledgeQuery as ChildPledgeQuery;
use ChurchCRM\Service\FinanceAuditService;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Collection\Collection;
use Propel\Runtime\Connection\ConnectionInterface;

/**
 * Skeleton subclass for representing a row from the 'deposit_dep' table.
 *
 *
 *
 * You should add additional methods to this class to meet the
 * application requirements.  This class will only be generated as
 * long as it does not already exist in the output directory.
 */
class Deposit extends BaseDeposit
{
    public function preDelete(?ConnectionInterface $con = null): bool
    {
        // The removed payments are recorded in finance history: the acting person before their rows.
        if ($con !== null) {
            FinanceAuditService::lockActor(null, $con);
        }
        $payments = PledgeQuery::create()
            ->filterByDepositPayments($this->getId())
            ->orderById()
            ->lockForUpdate()
            ->find($con);
        $removedGroups = [];
        foreach ($payments as $payment) {
            $removedGroups[(string) $payment->getGroupKey()][] = FinanceAuditService::snapshotRow($payment);
        }
        $payments->delete($con);
        $audit = new FinanceAuditService();
        foreach ($removedGroups as $groupKey => $before) {
            $audit->record('payment.delete', FinanceAuditService::ENTITY_PLEDGE_GROUP, (string) $groupKey, $before, null, null, $con);
        }
        PledgeQuery::create()
            ->filterByDepId($this->getId())
            ->filterByPledgeOrPayment(Pledge::TYPE_PLEDGE)
            ->update(['DepId' => null], $con);

        PledgeDenominationQuery::create()->filterByDepId($this->getId())->delete($con);

        return true;
    }

    /**
     * The payment rows on this deposit. A pledge is never money on a deposit, even when a row carries its id.
     */
    public function getPayments(?ConnectionInterface $con = null): Collection
    {
        return $this->getPledges(PledgeQuery::create()->filterByPledgeOrPayment(Pledge::TYPE_PAYMENT), $con);
    }

    public function getOFX(): \stdClass
    {
        $OFXReturn = new \stdClass();
        if (PledgeQuery::create()->filterByDepositPayments($this->getId())->filterOutGiftsInKind()->count() === 0) {
            throw new \Exception('No Payments on this Deposit', 404);
        }

        $orgName = 'ChurchCRM Deposit Data';
        $date = $this->getDate('Ymd');
        $accountId = 'deposit-' . $this->getId();
        $comment = self::ofxText((string) $this->getComment());
        $transactions = '';
        $balanceCents = 0;
        $sequence = 0;
        foreach ($this->getFundTotals() as $fund) {
            $amountCents = (int) round((float) $fund['Total'] * 100);
            $balanceCents += $amountCents;
            $sequence++;
            $transactions .= '<STMTTRN>' . PHP_EOL .
                '<TRNTYPE>CREDIT' . PHP_EOL .
                '<DTPOSTED>' . $date . PHP_EOL .
                '<TRNAMT>' . self::ofxAmount($amountCents) . PHP_EOL .
                '<FITID>' . $accountId . '-' . $sequence . PHP_EOL .
                '<NAME>' . $comment . PHP_EOL .
                '<MEMO>' . self::ofxText((string) $fund['Name']) . PHP_EOL .
                '</STMTTRN>' . PHP_EOL;
        }

        $OFXReturn->content = 'OFXHEADER:100' . PHP_EOL .
            'DATA:OFXSGML' . PHP_EOL .
            'VERSION:102' . PHP_EOL .
            'SECURITY:NONE' . PHP_EOL .
            'ENCODING:USASCII' . PHP_EOL .
            'CHARSET:1252' . PHP_EOL .
            'COMPRESSION:NONE' . PHP_EOL .
            'OLDFILEUID:NONE' . PHP_EOL .
            'NEWFILEUID:NONE' . PHP_EOL . PHP_EOL .
            '<OFX>' . PHP_EOL .
            '<SIGNONMSGSRSV1>' . PHP_EOL .
            '<SONRS>' . PHP_EOL .
            '<STATUS>' . PHP_EOL .
            '<CODE>0' . PHP_EOL .
            '<SEVERITY>INFO' . PHP_EOL .
            '</STATUS>' . PHP_EOL .
            '<DTSERVER>' . date('YmdHis[O:T]') . PHP_EOL .
            '<LANGUAGE>ENG' . PHP_EOL .
            '<FI>' . PHP_EOL .
            '<ORG>' . $orgName . PHP_EOL .
            '<FID>12345' . PHP_EOL .
            '</FI>' . PHP_EOL .
            '</SONRS>' . PHP_EOL .
            '</SIGNONMSGSRSV1>' . PHP_EOL .
            '<BANKMSGSRSV1>' . PHP_EOL .
            '<STMTTRNRS>' . PHP_EOL .
            '<TRNUID>' . $accountId . PHP_EOL .
            '<STATUS>' . PHP_EOL .
            '<CODE>0' . PHP_EOL .
            '<SEVERITY>INFO' . PHP_EOL .
            '</STATUS>' . PHP_EOL .
            '<STMTRS>' . PHP_EOL .
            '<CURDEF>' . CashDenominations::churchCurrencyCode() . PHP_EOL .
            '<BANKACCTFROM>' . PHP_EOL .
            '<BANKID>000000000' . PHP_EOL .
            '<ACCTID>' . $accountId . PHP_EOL .
            '<ACCTTYPE>CHECKING' . PHP_EOL .
            '</BANKACCTFROM>' . PHP_EOL .
            '<BANKTRANLIST>' . PHP_EOL .
            '<DTSTART>' . $date . PHP_EOL .
            '<DTEND>' . $date . PHP_EOL .
            $transactions .
            '</BANKTRANLIST>' . PHP_EOL .
            '<LEDGERBAL>' . PHP_EOL .
            '<BALAMT>' . self::ofxAmount($balanceCents) . PHP_EOL .
            '<DTASOF>' . $date . PHP_EOL .
            '</LEDGERBAL>' . PHP_EOL .
            '</STMTRS>' . PHP_EOL .
            '</STMTTRNRS>' . PHP_EOL .
            '</BANKMSGSRSV1>' . PHP_EOL .
            '</OFX>' . PHP_EOL;
        // Export file
        $OFXReturn->header = 'Content-Disposition: attachment; filename=ChurchCRM-Deposit-' . $this->getId() . '-' . date(SystemConfig::getValue('sDateFilenameFormat')) . '.ofx';

        return $OFXReturn;
    }

    private static function ofxAmount(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';
        $cents = abs($cents);

        return $sign . intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    private static function ofxText(string $value): string
    {
        $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $value = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value) ?? $value;
        $value = htmlspecialchars(trim($value), ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return mb_encode_numericentity($value, [0x80, 0x10FFFF, 0, 0x1FFFFF], 'UTF-8');
    }

    public function getTotalAmount()
    {
        return $this->getVirtualColumn('totalAmount');
    }

    public function getTotalChecks()
    {
        return PledgeQuery::create()
            ->filterByDepositPayments($this->getId())
            ->filterByMethod('CHECK')
            ->addAsColumn('sumAmount', 'SUM(' . PledgeTableMap::COL_PLG_AMOUNT . ')')
            ->find()
            ->getColumnValues('sumAmount')[0];
    }

    public function getTotalCash()
    {
        return PledgeQuery::create()
            ->filterByDepositPayments($this->getId())
            ->filterByMethod('CASH')
            ->addAsColumn('sumAmount', 'SUM(' . PledgeTableMap::COL_PLG_AMOUNT . ')')
            ->find()
            ->getColumnValues('sumAmount')[0];
    }

    public function getCountChecks()
    {
        return PledgeQuery::create()
            ->filterByDepositPayments($this->getId())
            ->groupByGroupKey()
            ->filterByMethod('CHECK')
            ->find()
            ->count();
    }

    public function getCountCash()
    {
        return PledgeQuery::create()
            ->filterByDepositPayments($this->getId())
            ->groupByGroupKey()
            ->filterByMethod('CASH')
            ->find()
            ->count();
    }

    /**
     * Money per fund on this deposit, as the bank receives it: gifts in kind are left out.
     */
    public function getFundTotals()
    {
        return PledgeQuery::create()
        ->filterByDepositPayments($this->getId())
        ->filterOutGiftsInKind()
        ->groupByFundId()
        ->addAsColumn('Total', 'SUM(' . PledgeTableMap::COL_PLG_AMOUNT . ')')
        ->joinDonationFund()
        ->addAsColumn('Name', DonationFundTableMap::COL_FUN_NAME)
        ->orderBy(DonationFundTableMap::COL_FUN_NAME)
        ->select(['Total', 'Name'])
        ->find();
    }

    public function getPledgesJoinAll(?Criteria $criteria = null, ?ConnectionInterface $con = null, $joinBehavior = Criteria::LEFT_JOIN)
    {
        $query = ChildPledgeQuery::create(null, $criteria);
        $query->joinWith('Family', Criteria::RIGHT_JOIN);
        $query->joinWith('DonationFund', Criteria::RIGHT_JOIN);

        return $this->getPledges($query, $con);
    }

    /**
     * Get the previous deposit (by ID).
     */
    public static function getPreviousDeposit(int $currentId): ?Deposit
    {
        return DepositQuery::create()
            ->filterById($currentId, Criteria::LESS_THAN)
            ->orderById(Criteria::DESC)
            ->findOne();
    }

    /**
     * Get the next deposit (by ID).
     */
    public static function getNextDeposit(int $currentId): ?Deposit
    {
        return DepositQuery::create()
            ->filterById($currentId, Criteria::GREATER_THAN)
            ->orderById(Criteria::ASC)
            ->findOne();
    }
}
