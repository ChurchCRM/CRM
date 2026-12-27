<?php

namespace ChurchCRM\model\ChurchCRM;

use ChurchCRM\model\ChurchCRM\Base\AddressSuggestion as BaseAddressSuggestion;

/**
 * Skeleton subclass for representing a row from the 'address_suggestion_asg' table.
 */
class AddressSuggestion extends BaseAddressSuggestion
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_ACCEPTED = 'accepted';
    public const STATUS_REJECTED = 'rejected';

    /** @return array{street: ?string, city: ?string, state: ?string, zip: ?string, country: ?string} */
    public function getValues(): array
    {
        return [
            'street'  => $this->getAddress1(),
            'city'    => $this->getCity(),
            'state'   => $this->getState(),
            'zip'     => $this->getZip(),
            'country' => $this->getCountry(),
        ];
    }
}
