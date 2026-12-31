<?php

declare(strict_types=1);

namespace ChurchCRM\Utils;

final class PhpCurl
{
    public static function available(): bool
    {
        return function_exists('curl_init');
    }

    public static function requiredMessage(): string
    {
        return gettext('This needs the cURL PHP extension. Ask your web host to enable it.');
    }
}
