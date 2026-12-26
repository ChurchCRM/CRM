<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

SystemURLs::init('', [], APP_ROOT);

/** A stored config row, as SystemConfig reads it. */
final class StoredWordingRow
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
}

$wording = ['sGivingStatementOpening', 'sGivingStatementClosing', 'sGivingStatementQuestions'];

// Unchanged wording goes through gettext(), which returns the msgid when no catalog is loaded.
// The msgid must be the stored default, or a church that never edited the wording would be
// treated as if it had.
SystemConfig::init();
foreach ($wording as $name) {
    Assert::same(SystemConfig::getConfigItem($name)->getDefault(), SystemConfig::getStatementWording($name), "$name default");
}

// The defaults speak of contributions, not payments, and carry no fixed office hours.
Assert::contains('contributions', SystemConfig::getStatementWording('sGivingStatementOpening'));
foreach ($wording as $name) {
    Assert::notContains('payment', SystemConfig::getStatementWording($name), "$name wording");
    Assert::notContains('9am', SystemConfig::getStatementWording($name), "$name wording");
}

// Wording the church wrote is printed exactly as written, including the old built-in text.
$written = [
    'sGivingStatementOpening' => 'Your gifts to Grace Church from',
    'sGivingStatementClosing' => 'Merci pour votre générosité.',
    'sGivingStatementQuestions' => 'If you have any questions or corrections to make to this report, please contact the church at the above number during business hours, 9am to 4pm, M-F.',
];
SystemConfig::init(array_map(static fn (string $name): StoredWordingRow => new StoredWordingRow($name, $written[$name]), $wording));
foreach ($written as $name => $value) {
    Assert::same($value, SystemConfig::getStatementWording($name), "$name as written");
}

Assert::exception(
    static fn (): string => SystemConfig::getStatementWording('sChurchName'),
    InvalidArgumentException::class,
);
