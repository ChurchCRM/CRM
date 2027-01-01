<?php

namespace ChurchCRM\Utils;

/**
 * The messenger networks a person or family can list: key, icon and profile link.
 */
final class MessengerLinks
{
    /** Room for an invite link, which is the only way to reach some MAX accounts. */
    public const int MAX_LENGTH = 255;

    public const NETWORKS = [
        'Facebook' => ['icon' => 'fa-brands fa-facebook', 'base' => 'https://www.facebook.com/'],
        'Telegram' => ['icon' => 'fa-brands fa-telegram', 'base' => 'https://t.me/'],
        'Max' => ['icon' => 'fa-solid fa-comment-dots', 'base' => 'https://max.ru/'],
        'VK' => ['icon' => 'fa-brands fa-vk', 'base' => 'https://vk.com/'],
    ];

    /**
     * A stored value is a username (with or without @) or an http(s) link; anything else has no link.
     */
    public static function url(string $network, string $value): ?string
    {
        $value = trim($value);
        if ($value === '' || !isset(self::NETWORKS[$network])) {
            return null;
        }
        if (preg_match('#^https?://#i', $value) === 1) {
            return $value;
        }

        return self::NETWORKS[$network]['base'] . rawurlencode(ltrim($value, '@'));
    }

    /**
     * What a card shows: the username, or the network's name when a link is stored.
     */
    public static function text(string $network, string $value): string
    {
        $value = trim($value);

        return preg_match('#^https?://#i', $value) === 1 ? self::label($network) : $value;
    }

    public static function label(string $network): string
    {
        return match ($network) {
            'Facebook' => gettext('Facebook'),
            'Telegram' => gettext('Telegram'),
            'Max' => gettext('MAX'),
            'VK' => gettext('VKontakte'),
        };
    }
}
