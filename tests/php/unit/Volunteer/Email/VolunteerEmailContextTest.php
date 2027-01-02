<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Volunteer\Email\VolunteerEmailContext;
use Tester\Assert;

require dirname(__DIR__, 3) . '/bootstrap.php';

SystemURLs::init('', [], APP_ROOT);

final readonly class VolunteerDateConfigRow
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

$midnight = new DateTimeImmutable('2026-12-30 00:00:00');
$timed = new VolunteerEmailContext('Ministry', start: $midnight, allDay: false);
$allDay = new VolunteerEmailContext('Ministry', start: $midnight, allDay: true);

foreach (['m/d/Y g:i a' => '12:00 AM', 'm/d/Y H:i' => '00:00'] as $format => $time) {
    SystemConfig::init([
        new VolunteerDateConfigRow('sDateFormatLong', 'm/d/Y'),
        new VolunteerDateConfigRow('sDateTimeFormat', $format),
    ], false);

    Assert::same('December 30 2026 ' . $time, $timed->getWhen());
    Assert::same('December 30 2026 ' . $time, $timed->withPortalLinks()->getWhen());
    Assert::same('December 30 2026', $allDay->getWhen());
    Assert::same('December 30 2026', $allDay->withPortalLinks()->getWhen());
}
Assert::same('', (new VolunteerEmailContext('Ministry'))->getWhen());
