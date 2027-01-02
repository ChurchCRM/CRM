<?php

namespace ChurchCRM\Authentication\AuthenticationProviders;

use ChurchCRM\Authentication\AuthenticationResult;
use ChurchCRM\Authentication\Requests\APITokenAuthenticationRequest;
use ChurchCRM\Authentication\Requests\AuthenticationRequest;
use ChurchCRM\Exceptions\NotImplementedException;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\model\ChurchCRM\UserQuery;
use ChurchCRM\Utils\LoggerUtils;

class APITokenAuthentication implements IAuthenticationProvider
{
    private ?User $currentUser = null;

    public function __serialize(): array
    {
        // Explicitly serialize only the essential properties that need to persist across requests
        return [
            'currentUser' => $this->currentUser,
        ];
    }

    public function __unserialize(array $data): void
    {
        // Restore the properties from serialized data
        $this->currentUser = $data['currentUser'] ?? null;
    }

    public function getCurrentUser(): ?User
    {
        return $this->currentUser;
    }

    public function authenticate(AuthenticationRequest $AuthenticationRequest): AuthenticationResult
    {
        if (!$AuthenticationRequest instanceof APITokenAuthenticationRequest) {
            throw new \Exception('Unable to process request as APITokenAuthenticationRequest');
        }
        $authenticationResult = new AuthenticationResult();
        $authenticationResult->isAuthenticated = false;
        $authenticationResult->preventRedirect = true;
        $token = $AuthenticationRequest->APIToken;
        $hash = User::hashApiKey($token);
        $this->currentUser = $token === '' ? null : UserQuery::create()->findOneByApiKey($hash);
        if ($this->currentUser !== null && !hash_equals((string) $this->currentUser->getApiKey(), $hash)) {
            $this->currentUser = null;
        }

        if ($this->currentUser !== null && $this->currentUser->isApiKeyExpired()) {
            LoggerUtils::getAuthLogger()->warning('API Key authentication refused: key expired', [
                'username' => $this->currentUser->getUserName(),
            ]);
            $this->currentUser = null;
        }

        $blockedReason = $this->currentUser?->getSignInBlockedReason();
        if ($blockedReason !== null) {
            LoggerUtils::getAuthLogger()->warning('API Key authentication refused: account cannot sign in', [
                'username' => $this->currentUser->getUserName(),
                'reason' => $blockedReason,
            ]);
            $this->currentUser = null;
        }

        $forcedStep = $this->currentUser === null ? null : LocalAuthentication::forcedStepPath($this->currentUser);
        if ($forcedStep !== null) {
            LoggerUtils::getAuthLogger()->warning('API Key authentication refused: account must finish a forced step', [
                'username' => $this->currentUser->getUserName(),
                'step' => $forcedStep,
            ]);
            $authenticationResult->message = LocalAuthentication::forcedStepMessage($forcedStep);
            $this->currentUser = null;
        }

        if (!empty($this->currentUser)) {
            $this->currentUser->recordApiKeyLastUsed();
            LoggerUtils::getAuthLogger()->debug(sprintf(gettext('User authenticated via API Key: %s'), $this->currentUser->getName()));
            $authenticationResult->isAuthenticated = true;
        } else {
            LoggerUtils::getAuthLogger()->warning(gettext('Unsuccessful API Key authentication attempt'));
        }

        return $authenticationResult;
    }

    public function validateUserSessionIsActive(bool $updateLastOperationTimestamp): AuthenticationResult
    {
        // APITokens are session-less, so just always say false.
        $authenticationResult = new AuthenticationResult();
        $authenticationResult->isAuthenticated = false;

        return $authenticationResult;
    }

    public function endSession(): void
    {
        $this->currentUser = null;
    }

    public function getPasswordChangeURL(): string
    {
        throw new NotImplementedException();
    }
}
