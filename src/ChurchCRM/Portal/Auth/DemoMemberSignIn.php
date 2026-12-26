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

    private const array EMAILS = [
        'nancy.hernandez@demo.churchcrm.io',
        'richard.scott2@demo.churchcrm.io',
    ];

    private const string CODE = '121040';

    /** @param Person[] $people */
    public static function seed(array $people): void
    {
        // Re-imports reuse volunteer ministries and their original assignments.
        $accounts = self::accounts();
        foreach ($accounts as $email => $account) {
            $person = PersonQuery::create()->findPk($account['person']);
            if ($person === null || $person->getEmail() !== $email || !self::allows($person)) {
                unset($accounts[$email]);
            }
        }
        foreach ($people as $person) {
            $email = $person->getEmail();
            if (in_array($email, self::EMAILS, true)) {
                $accounts[$email] ??= ['person' => (int) $person->getId(), 'family' => (int) $person->getFamId()];
            }
        }
        SystemConfig::setValue(self::CONFIG, json_encode($accounts, JSON_THROW_ON_ERROR), serverManaged: true);
    }

    public static function isAvailable(): bool
    {
        return self::accounts() !== [];
    }

    public static function signIn(string $email, string $code): bool
    {
        $account = self::accounts()[MemberSignInRule::normalizeEmail($email)] ?? null;
        if ($account === null || !hash_equals(self::CODE, trim($code))) {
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
        // Bind the public code to the imported person and household, including on subsequent requests.
        $account = self::accounts()[$person->getEmail()] ?? null;

        return $account !== null
            && $account['person'] === (int) $person->getId()
            && $account['family'] > 0
            && $account['family'] === (int) $person->getFamId()
            && !UserQuery::create()->filterByPersonId($person->getId())->exists();
    }

    /** @return array<string, array{person: int, family: int}> */
    private static function accounts(): array
    {
        if (!InstallSetupService::isDemoDataLoaded() || !SystemConfig::getBooleanValue('bMemberSignIn')) {
            return [];
        }

        $accounts = json_decode((string) SystemConfig::getValue(self::CONFIG), true);

        return is_array($accounts) ? array_intersect_key($accounts, array_fill_keys(self::EMAILS, true)) : [];
    }
}
