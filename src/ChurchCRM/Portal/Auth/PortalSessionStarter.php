<?php

namespace ChurchCRM\Portal\Auth;

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\model\ChurchCRM\Map\PersonSigninTableMap;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\PersonSignin;
use ChurchCRM\model\ChurchCRM\PersonSigninQuery;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\Portal\MemberLanguage;
use ChurchCRM\Service\FirstWalkService;
use ChurchCRM\Utils\DateTimeUtils;
use DateTimeImmutable;
use InvalidArgumentException;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;
use Throwable;

/**
 * The shared step (member sign-in design §5): the only code that starts a
 * portal session. Every way in ends here once the person is verified.
 */
final class PortalSessionStarter
{
    /**
     * @param User|null   $actor       the administrator, for ASSISTED (Login as Person) only
     * @param string|null $provenEmail for an email method, the address the code or link went to
     * @param string|null $auditDetail non-secret context for the audit row this step writes
     *
     * @throws PortalSignInRefusedException when the person may not sign in; the refusal is audited
     */
    public static function start(
        int $personId,
        SignInMethod $method,
        ?User $actor = null,
        ?string $provenEmail = null,
        ?string $auditDetail = null,
    ): PortalPrincipal {
        if ($method === SignInMethod::ASSISTED && !$actor instanceof User) {
            throw new InvalidArgumentException('Login as Person needs the acting administrator');
        }
        $actorUserId = $method === SignInMethod::ASSISTED ? (int) $actor->getId() : null;
        $provenEmail = $method->isEmail() && $provenEmail !== null && trim($provenEmail) !== '' ? trim($provenEmail) : null;

        $person = PersonQuery::create()->findPk($personId);
        $state = PersonSigninQuery::create()->findPk($personId);

        $refusal = PortalSignInRules::refusalReason($person, $state, $method);
        if ($refusal !== null) {
            SignInAudit::record(SignInAuditEvent::REFUSED, $person === null ? null : $personId, $method, $refusal, $actorUserId, $provenEmail, $auditDetail);

            throw new PortalSignInRefusedException($refusal);
        }

        if ($method->regeneratesSessionId()) {
            PortalSessionStore::regenerateId();
        }

        $now = new DateTimeImmutable('now', DateTimeUtils::getConfiguredTimezone());
        if ($method->updatesSignInRecord()) {
            $state ??= (new PersonSignin())->setPersonId($personId);
            $firstSignIn = $state->getFirstSignIn() === null;
            if ($firstSignIn) {
                $state->setFirstSignIn($now);
            }
            $state->setLastSignIn($now)->setLastMethod($method->value);
            if ($provenEmail !== null) {
                $state->setProvenEmail($provenEmail)->setProvenAt($now);
            }
            $pendingWalk = $firstSignIn || $state->getFirstWalk() === FirstWalkService::AWAITING_MEMBER;
            // The sign-in row and its tour state commit together.
            $connection = Propel::getWriteConnection(PersonSigninTableMap::DATABASE_NAME);
            $connection->beginTransaction();
            try {
                $state->save($connection);
                if ($pendingWalk) {
                    self::advanceFirstWalk($personId, $method, $firstSignIn, $connection);
                }
                $connection->commit();
            } catch (Throwable $e) {
                $connection->rollBack();

                throw $e;
            }
            if ($method->appliesMemberRule() && $state->getLanguage() === null) {
                MemberLanguage::chooseFromBrowser($personId, $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '');
            }
        }

        $principal = new PortalPrincipal(
            $personId,
            $method,
            $now,
            $state instanceof PersonSignin ? (int) $state->getSessionVersion() : 0,
            $actorUserId,
        );
        // Last before the save, so a failed sign-in leaves the staff session as it was.
        if ($method !== SignInMethod::ASSISTED) {
            LoginAsPerson::endForNewSignIn();
        }
        if ($method->replacesStaffSession()) {
            AuthenticationManager::endStaffSession();
        }
        PortalSessionStore::save($principal);
        SignInAudit::record(
            $method === SignInMethod::ASSISTED ? SignInAuditEvent::LOGIN_AS_STARTED : SignInAuditEvent::SIGNED_IN,
            $personId,
            $method,
            null,
            $actorUserId,
            $provenEmail,
            $auditDetail,
        );

        return $principal;
    }

    /**
     * A staff visit is not the member's own first sign-in: the tour waits for that.
     * Each write is conditional on the stored state, so an overlapping request can't
     * overwrite a tour another request already started, finished or skipped.
     */
    private static function advanceFirstWalk(int $personId, SignInMethod $method, bool $firstSignIn, ConnectionInterface $connection): void
    {
        $row = static fn (): PersonSigninQuery => PersonSigninQuery::create()->filterByPersonId($personId);
        if (!$method->appliesMemberRule()) {
            if ($firstSignIn) {
                $row()->filterByFirstWalk(null, Criteria::ISNULL)->update(['FirstWalk' => FirstWalkService::AWAITING_MEMBER], $connection);
            }

            return;
        }
        if ($firstSignIn) {
            $row()->filterByFirstWalk(null, Criteria::ISNULL)->update(['FirstWalk' => FirstWalkService::FIRST_STEP], $connection);
        }
        $row()->filterByFirstWalk(FirstWalkService::AWAITING_MEMBER)->update(['FirstWalk' => FirstWalkService::FIRST_STEP], $connection);
    }
}
