<?php

namespace ChurchCRM\Portal\Auth;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\UserQuery;
use ChurchCRM\Service\InstallSetupService;

final class DemoMemberSignIn
{
    public const string CONFIG = 'aDemoPortalMembers';

    // Fixed names: the public sign-in page must not show whatever a visitor renamed the person to.
    private const array MEMBERS = [
        'nancy.hernandez@demo.churchcrm.io' => 'Nancy Hernandez',
        'richard.scott2@demo.churchcrm.io' => 'Richard Scott',
    ];

    /** @param Person[] $people */
    public static function seed(array $people): void
    {
        // Re-imports reuse volunteer ministries and their original assignments.
        $accounts = self::storedAccounts();
        foreach ($accounts as $email => $account) {
            $person = PersonQuery::create()->findPk($account['person']);
            if ($person === null || $person->getEmail() !== $email || !self::isBoundTo($account, $person)) {
                unset($accounts[$email]);
            }
        }
        foreach ($people as $person) {
            $email = $person->getEmail();
            if (isset(self::MEMBERS[$email])) {
                $accounts[$email] ??= ['person' => (int) $person->getId(), 'family' => (int) $person->getFamId()];
            }
        }
        SystemConfig::setValue(self::CONFIG, json_encode($accounts, JSON_THROW_ON_ERROR), serverManaged: true);
    }

    /** @return array<string, string> email to name of each member the sign-in page offers */
    public static function members(): array
    {
        return array_intersect_key(self::MEMBERS, self::accounts());
    }

    public static function signIn(string $email): bool
    {
        $account = self::accounts()[MemberSignInRule::normalizeEmail($email)] ?? null;
        if ($account === null) {
            return false;
        }

        try {
            PortalSessionStarter::start($account['person'], SignInMethod::DEMO);
        } catch (PortalSignInRefusedException) {
            return false;
        }

        return true;
    }

    public static function allows(Person $person): bool
    {
        // Bind the public sign-in to the imported person and household, including on subsequent requests.
        $account = self::accounts()[$person->getEmail()] ?? null;

        return $account !== null && self::isBoundTo($account, $person);
    }

    /** @param array{person: int, family: int} $account */
    private static function isBoundTo(array $account, Person $person): bool
    {
        return $account['person'] === (int) $person->getId()
            && $account['family'] > 0
            && $account['family'] === (int) $person->getFamId()
            && !UserQuery::create()->filterByPersonId($person->getId())->exists();
    }

    /** @return array<string, array{person: int, family: int}> */
    private static function accounts(): array
    {
        return SystemConfig::getBooleanValue('bMemberSignIn') ? self::storedAccounts() : [];
    }

    /**
     * The seeded accounts whether member sign-in is on or off, so a reload while it is off keeps them.
     *
     * @return array<string, array{person: int, family: int}>
     */
    private static function storedAccounts(): array
    {
        if (!InstallSetupService::isDemoDataLoaded()) {
            return [];
        }

        $accounts = json_decode((string) SystemConfig::getValue(self::CONFIG), true);

        return is_array($accounts) ? array_intersect_key($accounts, self::MEMBERS) : [];
    }
}
