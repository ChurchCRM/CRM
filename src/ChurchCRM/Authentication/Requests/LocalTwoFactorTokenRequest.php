<?php

namespace ChurchCRM\Authentication\Requests;

class LocalTwoFactorTokenRequest extends AuthenticationRequest
{
    public function __construct(
        public string $TwoFACode,
        public bool $isRecoveryMode = false,
    ) {
    }
}
