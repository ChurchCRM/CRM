<?php

namespace ChurchCRM\Search;

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\Map\PledgeTableMap;
use ChurchCRM\model\ChurchCRM\Pledge;
use ChurchCRM\model\ChurchCRM\PledgeQuery;
use ChurchCRM\Service\FinancialService;
use ChurchCRM\Utils\CurrencyFormatter;
use ChurchCRM\Utils\LoggerUtils;
use Propel\Runtime\ActiveQuery\Criteria;

class FinancePaymentSearchResultProvider extends BaseSearchResultProvider
{
    public function __construct()
    {
        $this->pluralNoun = 'Payments';
    }

    public function getSearchResults(string $SearchQuery): SearchResultGroup
    {
        if (AuthenticationManager::getCurrentUser()->isFinanceEnabled()) {
            if (SystemConfig::getBooleanValue('bSearchIncludePayments')) {
                $this->addSearchResults($this->getPaymentSearchResults($SearchQuery));
                if (count(explode('-', $SearchQuery)) === 2) {
                    $range = explode('-', $SearchQuery);
                    $this->addSearchResults($this->getPaymentsWithValuesInRange((int) $range[0], (int) $range[1]));
                }
            }
        }

        return $this->formatSearchGroup();
    }

    private function getPaymentsWithValuesInRange(int $min, int $max): array
    {
        $searchResults = [];
        $id = 0;
        if ($max === 0) {
            $max = PHP_INT_MAX;
        }

        try {
            $Payments = PledgeQuery::create()
            ->filterByPledgeOrPayment(Pledge::TYPE_PAYMENT)
            ->addAsColumn('GroupAmount', 'SUM(' . PledgeTableMap::COL_PLG_AMOUNT . ')')
            ->addAsColumn('displayName', 'CONCAT("#",' . PledgeTableMap::COL_PLG_PLGID . ')')
            //->limit(SystemConfig::getValue("bSearchIncludePaymentsMax")) // this can't be limited here due to how Propel ORM doesn't handle HAVING clause nicely, so we do it in PHP
            ->groupByGroupKey()
            ->find();

            if ($Payments->count() > 0) {
                $id++;
                foreach ($Payments as $Payment) {
                    // I can't seem to get the SQL HAVING clause to work through Propel ORM to use
                    // both MIN and MAX value.  Just filter it in PHP
                    if ($Payment->getVirtualColumn('GroupAmount') >= $min && $Payment->getVirtualColumn('GroupAmount') <= $max) {
                        $searchResults[] = new SearchResult('finance-payment-' . $id, $this->amountLabel($Payment), $this->paymentUri($Payment));
                    }
                }
            }
        } catch (\Exception $e) {
            LoggerUtils::getAppLogger()->warning('Payment search failed', ['exception' => $e]);
        }

        return array_slice($searchResults, 0, SystemConfig::getIntValue('bSearchIncludePaymentsMax')); // since Propel ORM won't handle limit() nicely, do it in PHP
    }

    /**
     * @return SearchResult[]
     */
    private function getPaymentSearchResults(string $SearchQuery): array
    {
        $searchResults = [];
        $id = 0;

        try {
            $Payments = PledgeQuery::create()
            ->filterByPledgeOrPayment(Pledge::TYPE_PAYMENT)
            ->filterByCheckNo("$SearchQuery", Criteria::EQUAL)
            ->addAsColumn('displayName', 'CONCAT("#",' . PledgeTableMap::COL_PLG_PLGID . ')')
            ->limit(SystemConfig::getIntValue('bSearchIncludePaymentsMax'))
            ->groupByGroupKey()
            ->find();

            if ($Payments->count() > 0) {
                $id++;
                foreach ($Payments as $Payment) {
                    $searchResults[] = new SearchResult('finance-payment-' . $id, $this->checkLabel($Payment), $this->paymentUri($Payment));
                }
            }
        } catch (\Exception $e) {
            LoggerUtils::getAppLogger()->warning('Payment search failed', ['exception' => $e]);
        }

        return $searchResults;
    }

    private function checkLabel(Pledge $payment): string
    {
        return $payment->getDepId()
            ? sprintf(gettext('Check %1$s on Deposit %2$s'), $payment->getCheckNo(), $payment->getDepId())
            : sprintf(gettext('Check %s'), $payment->getCheckNo());
    }

    private function amountLabel(Pledge $payment): string
    {
        $amount = CurrencyFormatter::format($payment->getVirtualColumn('GroupAmount') ?? 0.0);

        return $payment->getDepId()
            ? sprintf(gettext('%1$s Payment on Deposit %2$s'), $amount, $payment->getDepId())
            : sprintf(gettext('%s Payment'), $amount);
    }

    private function paymentUri(Pledge $payment): string
    {
        return $payment->getDepId()
            ? SystemURLs::getRootPath() . '/finance/deposit/' . $payment->getDepId()
            : FinancialService::viewUrl($payment->getGroupKey(), Pledge::TYPE_PAYMENT);
    }
}
