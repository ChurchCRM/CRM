<?php

declare(strict_types=1);

use ChurchCRM\model\ChurchCRM\Property;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$property = (new Property())
    ->setProName('Allergies')
    ->setProDescription('has allergies.')
    ->setProPrompt('Which allergies?');

Assert::same('Allergies', $property->getTranslatedName());
Assert::same('has allergies.', $property->getTranslatedDescription());
Assert::same('Which allergies?', $property->getTranslatedPrompt());

$empty = (new Property())->setProName('Custom');
Assert::same('', $empty->getTranslatedPrompt(), 'a missing prompt stays empty');
Assert::same('Custom', $empty->getTranslatedName(), 'church-typed text stays as typed');
