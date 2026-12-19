<?php

namespace ChurchCRM\Plugins\HistoricalPaymentWriter;

use ChurchCRM\Plugin\AbstractPlugin;

class HistoricalPaymentWriterPlugin extends AbstractPlugin
{
    public function getId(): string
    {
        return 'historical-payment-writer';
    }

    public function getName(): string
    {
        return 'Historical Payment Writer';
    }

    public function getDescription(): string
    {
        return 'Cypress fixture plugin.';
    }

    public function boot(): void
    {
    }
}
