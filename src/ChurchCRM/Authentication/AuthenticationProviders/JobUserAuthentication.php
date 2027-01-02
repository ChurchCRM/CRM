<?php

namespace ChurchCRM\Authentication\AuthenticationProviders;

use ChurchCRM\Authentication\AuthenticationResult;
use ChurchCRM\Authentication\Requests\AuthenticationRequest;
use ChurchCRM\model\ChurchCRM\User;

/**
 * The user a background export runs as. Held for that job only: never written to the session.
 */
final class JobUserAuthentication implements IAuthenticationProvider
{
    public function __construct(private readonly User $user)
    {
    }

    public function authenticate(AuthenticationRequest $AuthenticationRequest): AuthenticationResult
    {
        $result = new AuthenticationResult();
        $result->message = '';

        return $result;
    }

    public function validateUserSessionIsActive(bool $updateLastOperationTimestamp): AuthenticationResult
    {
        $result = new AuthenticationResult();
        $result->isAuthenticated = true;
        $result->message = '';

        return $result;
    }

    public function getCurrentUser(): ?User
    {
        return $this->user;
    }

    public function endSession(): void
    {
    }

    public function getPasswordChangeURL(): string
    {
        return '';
    }
}
