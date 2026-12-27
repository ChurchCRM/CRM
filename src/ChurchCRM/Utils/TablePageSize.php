<?php

namespace ChurchCRM\Utils;

/** The "Rows per page" value My Account and the tables both use. */
class TablePageSize
{
    public const DEFAULT = 10;
    public const ALL = -1;

    /** A saved "05" means 5. Zero, other negatives and anything unreadable mean the default. */
    public static function normalize(?string $saved): int
    {
        if ($saved === null || preg_match('/^-?\d{1,4}$/', $saved) !== 1) {
            return self::DEFAULT;
        }
        $size = (int) $saved;

        return $size > 0 || $size === self::ALL ? $size : self::DEFAULT;
    }
}
