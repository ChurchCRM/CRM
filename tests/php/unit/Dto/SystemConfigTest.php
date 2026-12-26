<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

SystemURLs::init('', [], APP_ROOT);

/** A stored config row, as SystemConfig reads it. */
final class StoredConfigRow
{
    public bool $deleted = false;

    public function __construct(private readonly string $name, private readonly ?string $value)
    {
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getValue(): ?string
    {
        return $this->value;
    }

    public function delete(): void
    {
        $this->deleted = true;
    }
}

$rows = static fn (): array => [
    'declared' => new StoredConfigRow('sChurchName', 'Grace Church'),
    'retired' => new StoredConfigRow('bRetiredByAnUpgrade', '0'),
    'plugin' => new StoredConfigRow('plugin.example.enabled', '1'),
];

$kept = $rows();
SystemConfig::init(array_values($kept), false);
Assert::true(!$kept['retired']->deleted, 'database not current: a retired key\'s row is kept for the upgrade');
Assert::true(!$kept['declared']->deleted && SystemConfig::getValue('sChurchName') === 'Grace Church', 'database not current: a declared key is read');

$upgradeScript = $rows();
SystemConfig::init(array_values($upgradeScript));
Assert::true(!$upgradeScript['retired']->deleted, 'an upgrade script\'s own init() keeps a retired key\'s row');

$pruned = $rows();
SystemConfig::init(array_values($pruned), true);
Assert::true($pruned['retired']->deleted, 'database current: a retired key\'s row is deleted');
Assert::true(!$pruned['declared']->deleted, 'database current: a declared key\'s row stays');
Assert::true(!$pruned['plugin']->deleted, 'database current: a plugin row stays');

// Public calendar feed setting ranges (#13296): whole numbers only,
// 0 (unbounded / limit disabled) through the range top are accepted.
foreach (['iCalendarFeedMonthsBack' => 120, 'iCalendarFeedMonthsAhead' => 120, 'iCalendarFeedMaxEvents' => 10000] as $feedSetting => $feedMax) {
    Assert::same([0, $feedMax], SystemConfig::wholeNumberRange($feedSetting));
    Assert::null(SystemConfig::rangedWholeNumberError($feedSetting, '0'), $feedSetting . ': 0 is accepted');
    Assert::null(SystemConfig::rangedWholeNumberError($feedSetting, (string) $feedMax), $feedSetting . ': the range top is accepted');
    Assert::null(SystemConfig::rangedWholeNumberError($feedSetting, 7), $feedSetting . ': an integer value is accepted');
    Assert::notNull(SystemConfig::rangedWholeNumberError($feedSetting, '1.5'), $feedSetting . ': a fractional value is rejected');
    Assert::notNull(SystemConfig::rangedWholeNumberError($feedSetting, '-1'), $feedSetting . ': a negative value is rejected');
    Assert::notNull(SystemConfig::rangedWholeNumberError($feedSetting, (string) ($feedMax + 1)), $feedSetting . ': a value above the range is rejected');
    Assert::notNull(SystemConfig::rangedWholeNumberError($feedSetting, ''), $feedSetting . ': an empty value is rejected');
}
$feedPanel = SystemConfig::getSettingsConfig(['iCalendarFeedMonthsBack']);
Assert::same(0, $feedPanel[0]['min'], 'the settings panel control carries the range minimum');
Assert::same(120, $feedPanel[0]['max'], 'the settings panel control carries the range maximum');
Assert::same(1, $feedPanel[0]['step'], 'the settings panel control steps in whole numbers');
Assert::null(SystemConfig::wholeNumberRange('sChurchName'), 'a setting without a range has none');
Assert::null(SystemConfig::rangedWholeNumberError('sChurchName', 'anything'), 'a setting without a range is not range-checked');

SystemConfig::init();
Assert::same('default', SystemConfig::getValue('sTelemetryLevel'));
SystemConfig::init([new StoredConfigRow('sChurchName', 'Existing church')], false);
Assert::same('default', SystemConfig::getValue('sTelemetryLevel'));
foreach (['none', 'errors', 'warnings', 'full'] as $level) {
    SystemConfig::init([new StoredConfigRow('sTelemetryLevel', $level)], false);
    Assert::same($level, SystemConfig::getValue('sTelemetryLevel'));
}
