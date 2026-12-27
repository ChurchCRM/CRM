<?php

namespace ChurchCRM\Authentication\Requests;

class APITokenAuthenticationRequest extends AuthenticationRequest
{
    public function __construct(
        public string $APIToken,
    ) {
    }
}
