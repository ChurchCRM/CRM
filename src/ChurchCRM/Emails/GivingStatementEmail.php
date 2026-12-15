<?php

namespace ChurchCRM\Emails;

use ChurchCRM\dto\ChurchMetaData;
use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\Service\GivingStatementService;

class GivingStatementEmail extends BaseEmail
{
    public function __construct(array $toAddresses, Family $family, int $year, string $pdf, string $filename)
    {
        parent::__construct($toAddresses);

        $churchName = ChurchMetaData::getChurchName();
        $yearLabel = GivingStatementService::periodForYear($year)['label'];
        $this->mail->Subject = sprintf(gettext('%s Giving Statement'), $yearLabel);
        $this->mail->isHTML(false);
        $people = $family->getLivingPeople();
        $greeting = count($people) === 1
            ? sprintf(gettext('Dear %s,'), $people[0]->getFullName())
            : sprintf(gettext('Dear %s Family,'), $family->getName());
        $this->mail->Body = $greeting . "\n\n" . sprintf(
            gettext("Please find your %s giving statement from %s attached to this email.\n\nIf you have any questions, please contact the church office.\n\nThank you for your generosity."),
            $yearLabel,
            $churchName
        );
        $this->addStringAttachment($pdf, $filename);
    }

    public function getTokens(): array
    {
        return [];
    }

    protected function getFullURL(): string
    {
        return '';
    }

    protected function getButtonText(): string
    {
        return '';
    }
}
