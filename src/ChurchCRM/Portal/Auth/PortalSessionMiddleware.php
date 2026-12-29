<?php

namespace ChurchCRM\Portal\Auth;

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\PersonSignin;
use ChurchCRM\model\ChurchCRM\PersonSigninQuery;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\Service\EmailSignInService;
use ChurchCRM\Service\RememberedDeviceService;
use ChurchCRM\Slim\Middleware\BrowserRequestTrait;
use ChurchCRM\Slim\SlimUtils;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\LoggerUtils;
use ChurchCRM\Utils\RedirectUtils;
use DateTimeImmutable;
use DateTimeInterface;
use Laminas\Diactoros\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Exception\HttpForbiddenException;
use Throwable;

/**
 * The portal session gate for `/portal` and `/api/portal` (member sign-in
 * design §5). On every request it:
 *
 *  - refuses API keys: the portal acts only for the session's own person;
 *  - reloads the person and their sign-in row, and ends the portal session when
 *    the rules no longer hold, the session version changed, it sat idle for
 *    `iPortalIdleMinutes`, or it is a member's session and member sign-in is off;
 *  - turns a signed-in staff session into a STAFF principal for its own person
 *    through the shared step (§6.4);
 *  - otherwise starts a DEVICE session from a remembered device's cookie, and
 *    replaces its token (§6.2);
 *  - records the activity, except during Login as Person.
 *
 * A STAFF principal outlives its staff session's own timeout: from then on it
 * is a portal session like any other, and staff routes refuse it.
 */
final class PortalSessionMiddleware implements MiddlewareInterface
{
    use BrowserRequestTrait;

    public const string PRINCIPAL_ATTRIBUTE = 'portalPrincipal';

    private const int ACTIVITY_WRITE_SECONDS = 60;

    /** @var array{personId: int, timedOut: bool}|null */
    private ?array $endedLoginAsPerson = null;

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        PortalContext::reset();
        $this->endedLoginAsPerson = null;

        if ($request->getHeaderLine('x-api-key') !== '') {
            throw new HttpForbiddenException(
                $request,
                gettext('The Member Portal is only available to a signed-in person, not to API clients.')
            );
        }

        $staffUser = PortalContext::activeStaffUser();
        $memberSignInOn = EmailSignInService::isEnabled();
        [$principal, $person, $state] = $this->currentSession($staffUser, $memberSignInOn);
        if ($this->endedLoginAsPerson !== null) {
            PortalContext::set(null, null, null);

            return $this->loginAsPersonEnded($request, $this->endedLoginAsPerson);
        }

        if ($staffUser instanceof User && !$principal instanceof PortalPrincipal) {
            try {
                $principal = PortalSessionStarter::start((int) $staffUser->getPersonId(), SignInMethod::STAFF);
            } catch (PortalSignInRefusedException) {
                PortalContext::set(null, null, null);

                throw new HttpForbiddenException($request, gettext('You cannot open the Member Portal. Please contact the church office.'));
            }
            $person = PersonQuery::create()->findPk($principal->personId);
            $state = PersonSigninQuery::create()->findPk($principal->personId);
        }

        $deviceToken = null;
        // Checked before resume(), which replaces the token and signs the device out
        // when the shared step refuses: a device waits while member sign-in is off.
        if (!$principal instanceof PortalPrincipal && !$staffUser instanceof User && RememberedDeviceCookie::isPresent($request) && $memberSignInOn) {
            $deviceToken = (new RememberedDeviceService())->resume(RememberedDeviceCookie::read($request));
            if (!$deviceToken instanceof RememberedDeviceToken) {
                PortalContext::set(null, null, null);

                return RememberedDeviceCookie::without($this->signedOut($request));
            }
            $principal = PortalSessionStore::load();
            $person = PersonQuery::create()->findPk($principal->personId);
            $state = PersonSigninQuery::create()->findPk($principal->personId);
        }

        if (!$principal instanceof PortalPrincipal) {
            PortalContext::set(null, null, null);

            return $this->signedOut($request);
        }

        PortalSessionStore::touch();
        $this->recordActivity($principal, $state);
        PortalContext::set($principal, $person, $staffUser);

        try {
            $response = $handler->handle($request->withAttribute(self::PRINCIPAL_ATTRIBUTE, $principal));
        } catch (Throwable $error) {
            if ($deviceToken instanceof RememberedDeviceToken) {
                RememberedDeviceCookie::sendWithError($deviceToken);
            }

            throw $error;
        }

        return $deviceToken instanceof RememberedDeviceToken ? RememberedDeviceCookie::with($response, $deviceToken) : $response;
    }

    /**
     * The stored principal with its person and sign-in row, or nulls after
     * ending a session that may not continue.
     *
     * @return array{0: PortalPrincipal|null, 1: Person|null, 2: PersonSignin|null}
     */
    private function currentSession(?User $staffUser, bool $memberSignInOn): array
    {
        $principal = PortalSessionStore::load();
        if (!$principal instanceof PortalPrincipal) {
            return [null, null, null];
        }

        $person = PersonQuery::create()->findPk($principal->personId);
        $state = PersonSigninQuery::create()->findPk($principal->personId);

        $reason = PortalSignInRules::refusalReason($person, $state, $principal->method);
        if ($reason === null && !$memberSignInOn && $principal->method->appliesMemberRule()) {
            $reason = SignInReason::MEMBER_SIGN_IN_OFF;
        }
        if ($reason === null && $principal->sessionVersion !== ($state instanceof PersonSignin ? (int) $state->getSessionVersion() : 0)) {
            $reason = SignInReason::SESSION_VERSION;
        }
        if ($reason === null && $this->isIdle()) {
            $reason = SignInReason::IDLE;
        }
        if ($reason === null && $staffUser instanceof User && !self::belongsToStaffSession($principal, $staffUser)) {
            $reason = SignInReason::REPLACED;
        }
        $deviceId = PortalSessionStore::deviceId();
        if ($reason === null && $deviceId !== null && RememberedDeviceService::isSignedOut($deviceId)) {
            $reason = SignInReason::DEVICE_REMOVED;
        }
        if ($reason === null && $principal->isAssisted() && !LoginAsPerson::keepStaffSessionAlive()) {
            $reason = SignInReason::IDLE;
        }

        if ($reason !== null) {
            PortalSessionStore::clear();
            SignInAudit::record(
                SignInAuditEvent::SESSION_ENDED,
                $person instanceof Person ? $principal->personId : null,
                $principal->method,
                $reason,
                $principal->actorUserId,
            );
            if ($principal->isAssisted()) {
                LoginAsPerson::endedByPortal($reason);
                $this->endedLoginAsPerson = ['personId' => $principal->personId, 'timedOut' => $reason === SignInReason::IDLE];
            }

            return [null, null, null];
        }

        return [$principal, $person, $state];
    }

    /**
     * After a timeout the administrator signs in again; after any other end their
     * staff session is back, on the person's page.
     *
     * @param array{personId: int, timedOut: bool} $ended
     */
    private function loginAsPersonEnded(ServerRequestInterface $request, array $ended): ResponseInterface
    {
        if (!$this->isBrowserRequest($request)) {
            $response = new Response();
            $response->getBody()->write(json_encode(SlimUtils::buildErrorPayload(gettext('No logged in user'), 401)));

            return $response->withStatus(401)->withHeader('Content-Type', 'application/json');
        }

        $location = $ended['timedOut']
            ? AuthenticationManager::getStaffSignInURL()
            : SystemURLs::getRootPath() . '/people/view/' . $ended['personId'];

        return (new Response())->withStatus(302)->withHeader('Location', $location);
    }

    public static function isIdleTimestamp(?int $lastActivity, int $idleMinutes, int $now): bool
    {
        if ($lastActivity === null) {
            return true;
        }

        return $idleMinutes > 0 && $now - $lastActivity > $idleMinutes * 60;
    }

    private function isIdle(): bool
    {
        return self::isIdleTimestamp(
            PortalSessionStore::lastActivity(),
            SystemConfig::getIntValue('iPortalIdleMinutes'),
            time(),
        );
    }

    /**
     * A staff session on this browser owns the portal session only when it is
     * that person's STAFF principal, or that administrator's Login as Person.
     * Anything else was left by somebody else and is replaced.
     */
    private static function belongsToStaffSession(PortalPrincipal $principal, User $staffUser): bool
    {
        return match ($principal->method) {
            SignInMethod::STAFF => $principal->personId === (int) $staffUser->getPersonId(),
            SignInMethod::ASSISTED => $principal->actorUserId === (int) $staffUser->getId(),
            default => false,
        };
    }

    private function recordActivity(PortalPrincipal $principal, ?PersonSignin $state): void
    {
        if (!$principal->method->updatesSignInRecord()) {
            return;
        }

        try {
            $now = new DateTimeImmutable('now', DateTimeUtils::getConfiguredTimezone());
            $last = $state?->getLastActivity();
            if (!$last instanceof DateTimeInterface || $now->getTimestamp() - $last->getTimestamp() >= self::ACTIVITY_WRITE_SECONDS) {
                $state ??= (new PersonSignin())->setPersonId($principal->personId);
                $state->setLastActivity($now)->save();
                $deviceId = PortalSessionStore::deviceId();
                if ($deviceId !== null) {
                    RememberedDeviceService::recordUse($deviceId, $now);
                }
            }
        } catch (Throwable $e) {
            LoggerUtils::getAppLogger()->warning('Could not record Member Portal activity', [
                'personId' => $principal->personId,
                'message' => $e->getMessage(),
            ]);
        }
    }

    private function signedOut(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->isBrowserRequest($request)) {
            $response = new Response();
            $response->getBody()->write(json_encode(SlimUtils::buildErrorPayload(gettext('No logged in user'), 401)));

            return $response->withStatus(401)->withHeader('Content-Type', 'application/json');
        }

        $uri = $request->getUri();
        $safePath = RedirectUtils::stripAndValidatePath($uri->getQuery() !== '' ? $uri->getPath() . '?' . $uri->getQuery() : $uri->getPath());
        if ($safePath !== '') {
            $_SESSION['location'] = $safePath;
        }

        return (new Response())->withStatus(302)->withHeader('Location', AuthenticationManager::getPortalLoginURL());
    }
}
