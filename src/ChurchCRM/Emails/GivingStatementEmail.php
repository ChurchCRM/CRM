<?php

namespace ChurchCRM\Emails;

use ChurchCRM\dto\ChurchMetaData;
use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\Service\GivingStatementService;
use ChurchCRM\Utils\DateTimeUtils;

class GivingStatementEmail extends BaseEmail
{
    public function __construct(array $toAddresses, Family $family, int $year, string $pdf, string $filename, string $asOf)
    {
        parent::__construct($toAddresses);

        $churchName = ChurchMetaData::getChurchName();
        $period = GivingStatementService::periodForYear($year);
        $yearLabel = $period['label'];
        $yearToDate = GivingStatementService::isYearToDate($period['startDate'], $period['endDate'], $asOf);
        $this->mail->Subject = sprintf($yearToDate ? gettext('%s Year-to-Date Giving Statement') : gettext('%s Giving Statement'), $yearLabel);
        $this->mail->isHTML(false);
        $people = $family->getLivingPeople();
        $greeting = count($people) === 1
            ? sprintf(gettext('Dear %s,'), $people[0]->getFullName())
            : sprintf(gettext('Dear %s Family,'), $family->getName());
        $this->mail->Body = $greeting . "\n\n" . ($yearToDate
            ? sprintf(
                gettext('Please find your %s year-to-date giving statement, as of %s, from %s attached to this email. The year is not over, so this is not your final statement.'),
                $yearLabel,
                DateTimeUtils::formatDate($asOf),
                $churchName
            ) . "\n\n" . gettext("If you have any questions, please contact the church office.\n\nThank you for your generosity.")
            : sprintf(
                gettext("Please find your %s giving statement from %s attached to this email.\n\nIf you have any questions, please contact the church office.\n\nThank you for your generosity."),
                $yearLabel,
                $churchName
            ));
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
