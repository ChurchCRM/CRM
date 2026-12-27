<?php

namespace ChurchCRM\Authentication\Requests;

class LocalUsernamePasswordRequest extends AuthenticationRequest
{
    public function __construct(
        public string $username,
        public string $password,
    ) {
    }
}
