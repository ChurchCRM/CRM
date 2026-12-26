<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\DateTimeUtils;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

SystemURLs::init('', [], APP_ROOT);

final class FormatDateConfigRow
{
    public function __construct(private readonly string $name, private readonly string $value)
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
        new FormatDateConfigRow('sDateFormatLong', $longDate),
        new FormatDateConfigRow('sDateTimeFormat', $dateTime),
    ], false);
};

$evening = new DateTimeImmutable('2026-12-25 21:39:00');
$morning = new DateTimeImmutable('2026-12-25 09:05:00');

$withFormats('d.m.Y', 'd.m.Y H:i');
Assert::same('25 December 2026 21:39', DateTimeUtils::formatDate($evening, true), 'H uses 24-hour clock');
Assert::same('25 December 2026 09:05', DateTimeUtils::formatDate($morning, true), 'H zero-pads morning hours');
Assert::same('25 December 2026', DateTimeUtils::formatDate($evening, false), 'bWithTime=false omits time');

$withFormats('d/m/Y', 'd/m/Y G:i');
Assert::same('25 December 2026 21:39', DateTimeUtils::formatDate($evening, true), 'G uses 24-hour clock');

$withFormats('m/d/Y', 'm/d/Y g:i a');
Assert::same('December 25 2026 9:39 PM', DateTimeUtils::formatDate($evening, true), 'default 12-hour g format unchanged');

$withFormats('m/d/Y', 'm/d/Y h:i A');
Assert::same('December 25 2026 9:39 PM', DateTimeUtils::formatDate($evening, true), '12-hour h format unchanged');

$withFormats('m/d/Y', 'm/d/Y \H g:i a');
Assert::same('December 25 2026 9:39 PM', DateTimeUtils::formatDate($evening, true), 'escaped H does not trigger 24-hour clock');

$withFormats('m/d/Y', 'm/d/Y \G g:i a');
Assert::same('December 25 2026 9:39 PM', DateTimeUtils::formatDate($evening, true), 'escaped G does not trigger 24-hour clock');

$withFormats('d.m.Y', 'd.m.Y \\\\H:i');
Assert::same('25 December 2026 21:39', DateTimeUtils::formatDate($evening, true), 'escaped backslash before H still triggers 24-hour clock');

$withFormats('m/d/Y', '');
Assert::same('December 25 2026 9:39 PM', DateTimeUtils::formatDate($evening, true), 'empty format falls back to 12-hour clock');
Assert::same('', DateTimeUtils::formatDate('', true), 'empty date stays empty');
Assert::same('', DateTimeUtils::formatDate('0000-00-00 00:00:00', true), 'zero date stays empty');
