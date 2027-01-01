<?php

namespace ChurchCRM\model\ChurchCRM;

use ChurchCRM\model\ChurchCRM\Base\LifecycleType as BaseLifecycleType;

/**
 * A kind of church register entry. The kind decides what an entry holds:
 * one person, a married couple, or a funeral beside the date deceased.
 */
class LifecycleType extends BaseLifecycleType
{
    public const KIND_GENERAL = 'general';
    public const KIND_MARRIAGE = 'marriage';
    public const KIND_FUNERAL = 'funeral';

    /** The church's own name, or the built-in name for the key in the reader's language. */
    public function getDisplayName(): string
    {
        $name = trim((string) $this->getName());
        if ($name !== '') {
            return $name;
        }

        return match ($this->getKey()) {
            'baptism' => gettext('Baptism'),
            'dedication' => gettext('Dedication'),
            'confirmation' => gettext('Confirmation'),
            'marriage' => gettext('Marriage'),
            'ordination' => gettext('Ordination'),
            'funeral' => gettext('Funeral'),
            default => (string) $this->getKey(),
        };
    }

    public function isMarriage(): bool
    {
        return $this->getKind() === self::KIND_MARRIAGE;
    }

    public function isFuneral(): bool
    {
        return $this->getKind() === self::KIND_FUNERAL;
    }
}
