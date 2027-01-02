<?php

declare(strict_types=1);

namespace ChurchCRM\Service;

use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

// Plain page names stay; numbers become {id}; anything else becomes {other}.
Assert::same('/', TelemetryService::cleanNotFoundPath(''));
Assert::same('/', TelemetryService::cleanNotFoundPath('/'));
Assert::same('/v2/people/{other}/{id}', TelemetryService::cleanNotFoundPath('/v2/people/person/1234'));
Assert::same('/{other}', TelemetryService::cleanNotFoundPath('/index.php'));

// No query string, fragment, scheme or host reaches the path.
Assert::same('/{other}', TelemetryService::cleanNotFoundPath('/old-page?email=maria@example.com&id=9'));
Assert::same('/{other}', TelemetryService::cleanNotFoundPath('/old-page#section'));
Assert::same('/{other}', TelemetryService::cleanNotFoundPath('https://church.example.org/old-page'));

// Names a church chose (surnames, emails, mixed case) never appear.
Assert::same('/people/{other}/{other}', TelemetryService::cleanNotFoundPath('/people/Smith/John'));
Assert::same('/{other}', TelemetryService::cleanNotFoundPath('/maria.garcia@example.com'));
Assert::same('/{other}/{other}', TelemetryService::cleanNotFoundPath('/..%2fsecret/Ab Cd'));

// Deeper than six segments: the rest is dropped.
Assert::same('/{other}/{other}/{other}/{other}/{other}/{other}', TelemetryService::cleanNotFoundPath('/a/b/c/d/e/f/g/h'));
