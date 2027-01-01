<?php

declare(strict_types=1);

use ChurchCRM\Utils\MessengerLinks;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

Assert::same('https://t.me/ivan_p', MessengerLinks::url('Telegram', 'ivan_p'));
Assert::same('https://t.me/ivan_p', MessengerLinks::url('Telegram', ' @ivan_p '));
Assert::same('https://vk.com/id1', MessengerLinks::url('VK', 'id1'));
Assert::same('https://max.ru/anna', MessengerLinks::url('Max', 'anna'));
Assert::same('https://www.facebook.com/olga', MessengerLinks::url('Facebook', 'olga'));
Assert::same('https://t.me/joinchat/abc', MessengerLinks::url('Telegram', 'https://t.me/joinchat/abc'));
Assert::same('https://t.me/a%2Fb%22', MessengerLinks::url('Telegram', 'a/b"'));
Assert::same('https://t.me/javascript%3Aalert%281%29', MessengerLinks::url('Telegram', 'javascript:alert(1)'));
Assert::null(MessengerLinks::url('Telegram', '  '));
Assert::null(MessengerLinks::url('Unknown', 'x'));
