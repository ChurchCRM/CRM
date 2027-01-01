<?php

declare(strict_types=1);

use ChurchCRM\Bootstrapper;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Portal\MemberLanguage;
use ChurchCRM\Utils\CustomFieldUtils;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

SystemURLs::init('', [], APP_ROOT);
SystemConfig::init();

$configs = new ReflectionProperty(SystemConfig::class, 'configs');
$value = static fn (string $value): object => new class($value) {
    public function __construct(private string $value)
    {
    }

    public function getValue(): string
    {
        return $this->value;
    }
};
$setLanguage = static function (string $language) use ($configs, $value): void {
    $map = $configs->getValue();
    $map['sLanguage'] = $value($language);
    $configs->setValue(null, $map);
};

$setLanguage('xx_NOWHERE');
Assert::same('en_US', Bootstrapper::churchLocale(), 'an unknown church locale is US English');
Assert::same('English (United States)', MemberLanguage::picker(1)['churchName'], 'the portal picker names the English church language');
Assert::same('en-US', CustomFieldUtils::wizardFormats()['dateLocale'], 'the create wizard formats dates in US English');

$setLanguage('');
Assert::same('en_US', Bootstrapper::churchLocale(), 'an unset church locale is US English');

$setLanguage('de_DE');
Assert::same('de_DE', Bootstrapper::churchLocale(), 'a supported church locale is kept');
Assert::same('de-DE', CustomFieldUtils::wizardFormats()['dateLocale'], 'the create wizard formats dates in the supported church locale');
