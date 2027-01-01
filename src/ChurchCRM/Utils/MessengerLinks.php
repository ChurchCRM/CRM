<?php

namespace ChurchCRM\Utils;

/**
 * The messenger networks a person or family can list: key, label, icon and profile link.
 */
final class MessengerLinks
{
    public const NETWORKS = [
        'Facebook' => ['label' => 'Facebook', 'icon' => 'fa-brands fa-facebook', 'base' => 'https://www.facebook.com/'],
        'Telegram' => ['label' => 'Telegram', 'icon' => 'fa-brands fa-telegram', 'base' => 'https://t.me/'],
        'Max' => ['label' => 'MAX', 'icon' => 'fa-solid fa-comment-dots', 'base' => 'https://max.ru/'],
        'VK' => ['label' => 'VKontakte', 'icon' => 'fa-brands fa-vk', 'base' => 'https://vk.com/'],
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
}
