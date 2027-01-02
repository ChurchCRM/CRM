<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\DateTimeUtils;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

SystemURLs::init('', [], APP_ROOT);

final readonly class DisplayFormatConfigRow
{
    public function __construct(private string $name, private string $value)
    {
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getValue(): string
    {
        return $this->value;
    }

    public function delete(): void
    {
    }
}

$withFormats = static function (string $longDate, string $dateTime): void {
    SystemConfig::init([
        new DisplayFormatConfigRow('sDateFormatLong', $longDate),
        new DisplayFormatConfigRow('sDateTimeFormat', $dateTime),
    ], false);
};

$date = new DateTimeImmutable('2030-03-07 14:05:00');

$withFormats('m/d/Y', 'm/d/Y g:i a');
Assert::same('g:i A', DateTimeUtils::displayTimeFormat());
Assert::same('2:05 PM', DateTimeUtils::formatDisplayTime($date));
Assert::same('03/07/2030', DateTimeUtils::formatDisplayDate($date));

$withFormats('d/m/Y', 'd/m/Y H:i');
Assert::same('H:i', DateTimeUtils::displayTimeFormat());
Assert::same('14:05', DateTimeUtils::formatDisplayTime($date));
Assert::same('07/03/2030', DateTimeUtils::formatDisplayDate($date));

Assert::same('', DateTimeUtils::formatDisplayDate(null));
Assert::same('', DateTimeUtils::formatDisplayTime(null));
