<?php

namespace ChurchCRM\model\ChurchCRM;

use ChurchCRM\model\ChurchCRM\Base\Property as BaseProperty;

/**
 * Skeleton subclass for representing a row from the 'property_pro' table.
 *
 *
 *
 * You should add additional methods to this class to meet the
 * application requirements.  This class will only be generated as
 * long as it does not already exist in the output directory.
 */
class Property extends BaseProperty
{
    /** Shipped starter text is translated; text a church typed stays as typed. */
    public function getTranslatedName(): string
    {
        return self::translate((string) $this->getProName());
    }

    public function getTranslatedPrompt(): string
    {
        return self::translate((string) $this->getProPrompt());
    }

    public function getTranslatedDescription(): string
    {
        return self::translate((string) $this->getProDescription());
    }

    private static function translate(string $text): string
    {
        return $text === '' ? '' : gettext($text);
    }
}
