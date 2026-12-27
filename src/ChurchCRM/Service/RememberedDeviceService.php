<?php

namespace ChurchCRM\Service;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\Emails\signin\DeviceSignedOutEmail;
use ChurchCRM\model\ChurchCRM\Map\PersonDeviceTableMap;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonDevice;
use ChurchCRM\model\ChurchCRM\PersonDeviceQuery;
use ChurchCRM\model\ChurchCRM\PersonDeviceToken;
use ChurchCRM\model\ChurchCRM\PersonDeviceTokenQuery;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\Portal\Auth\DeviceTokenVerdict;
use ChurchCRM\Portal\Auth\PortalSessionStarter;
use ChurchCRM\Portal\Auth\PortalSessionStore;
use ChurchCRM\Portal\Auth\PortalSignInRefusedException;
use ChurchCRM\Portal\Auth\RememberedDeviceToken;
use ChurchCRM\Portal\Auth\SignInAudit;
use ChurchCRM\Portal\Auth\SignInAuditEvent;
use ChurchCRM\Portal\Auth\SignInMethod;
use ChurchCRM\Portal\Auth\SignInReason;
use ChurchCRM\Portal\MemberLanguage;
use ChurchCRM\Utils\AfterResponse;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\LoggerUtils;
use ChurchCRM\Utils\RequestUtils;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Propel;
use Throwable;

/**
 * Remembered devices (member sign-in design §6.2): a device the member said is
 * their own starts a new portal session through the shared step once the old
 * one has gone idle or closed.
 *
 * A device works for `iRememberDeviceDays` from the day the member ticked the
 * box, counted with the current setting, so lowering it (or setting 0) cuts
 * existing devices short. Its token is replaced at each use, and the token it
 * replaced still signs in for a short grace, so two tabs or parallel requests
 * that resume together do not sign each other out. Every replaced token is
 * kept by hash for as long as the device: one used again after its grace
 * means two browsers hold the cookie, so the device is signed out for both
 * and the member is told.
 */
final class RememberedDeviceService
{
    public const string KIND_BROWSER = 'browser';
    public const string AUDIT_PREVIOUS_TOKEN = 'previous_token';
    public const string AUDIT_NO_EMAIL = 'no_email';
    public const string AUDIT_NOTICE_THROTTLED = 'notice_throttled';
    public const string BUCKET_REUSE_NOTICE = 'portal-device.reuse-notice';

    private const string DB_TIME = 'Y-m-d H:i:s';
    private const int KEEP_REMOVED_DAYS = 30;
    private const int REUSE_NOTICES_PER_PERSON_PER_DAY = 3;
    private const int DAY = 86400;

    public static function lifetimeDays(): int
    {
        return max(0, SystemConfig::getIntValue('iRememberDeviceDays'));
    }

    /**
     * The person's devices that can still sign in: not signed out, and within
     * both their stored expiry and today's lifetime setting.
     */
    public static function liveDevicesQuery(int $personId): PersonDeviceQuery
    {
        $now = self::now();

        return PersonDeviceQuery::create()
            ->filterByPersonId($personId)
            ->filterByKind(self::KIND_BROWSER)
            ->filterByRevokedAt(null, Criteria::ISNULL)
            ->filterByExpiresAt($now->format(self::DB_TIME), Criteria::GREATER_THAN)
            ->filterByCreatedAt($now->modify(sprintf('-%d days', self::lifetimeDays()))->format(self::DB_TIME), Criteria::GREATER_THAN);
    }

    public function remember(int $personId, SignInMethod $method, string $userAgent): ?RememberedDeviceToken
    {
        $days = self::lifetimeDays();
        if ($days === 0) {
            return null;
        }

        $now = self::now();
        $token = self::newToken();
        $label = self::labelFor($userAgent);
        $device = (new PersonDevice())
            ->setPersonId($personId)
            ->setTokenHash(self::hash($token))
            ->setKind(self::KIND_BROWSER)
            ->setLabel($label)
            ->setCreatedAt($now)
            ->setLastUsedAt($now)
            ->setExpiresAt($now->modify(sprintf('+%d days', $days)));
        $device->save();

        PortalSessionStore::setDeviceId((int) $device->getId());
        SignInAudit::record(SignInAuditEvent::DEVICE_ADDED, $personId, $method, detail: $label);
        $this->removeOldDevices($now);

        return new RememberedDeviceToken((int) $device->getId(), $token, self::expiryOf($device, $days));
    }

    /**
     * Starts a portal session from a device cookie, or returns null when the
     * cookie may not sign in. The token is spent before the shared step runs,
     * and a refusal signs the device out.
     */
    public function resume(string $token): ?RememberedDeviceToken
    {
        $hash = self::hash($token);
        $device = PersonDeviceQuery::create()
            ->filterByKind(self::KIND_BROWSER)
            ->findOneByTokenHash($hash);
        if (!$device instanceof PersonDevice) {
            return $this->resumeWithReplacedToken($hash);
        }

        $now = self::now();
        $verdict = DeviceTokenVerdict::of($device, null, $now, self::lifetimeDays());
        if ($verdict !== DeviceTokenVerdict::CURRENT) {
            $this->refuse($device, $verdict);

            return null;
        }

        $newToken = self::newToken();
        if (!$this->replaceToken($device, $hash, $newToken, $now)) {
            // A parallel request with the same cookie replaced the token first.
            return $this->resumeWithReplacedToken($hash);
        }

        if (!$this->startSession($device)) {
            return null;
        }
        $this->removeOldDevices($now);

        return new RememberedDeviceToken((int) $device->getId(), $newToken, self::expiryOf($device, self::lifetimeDays()));
    }

    /**
     * @return array<int, array{id: int, label: string, addedAt: string, lastUsedAt: string, isThisDevice: bool}>
     */
    public function listForPerson(int $personId, ?int $thisDeviceId): array
    {
        $devices = self::liveDevicesQuery($personId)
            ->orderByLastUsedAt(Criteria::DESC)
            ->orderById(Criteria::DESC)
            ->find();

        $rows = [];
        foreach ($devices as $device) {
            $rows[] = [
                'id' => (int) $device->getId(),
                'label' => (string) ($device->getLabel() ?? ''),
                'addedAt' => self::formatTime($device->getCreatedAt()),
                'lastUsedAt' => self::formatTime($device->getLastUsedAt() ?? $device->getCreatedAt()),
                'isThisDevice' => (int) $device->getId() === $thisDeviceId,
            ];
        }

        return $rows;
    }

    /**
     * The member, or an administrator on the person page, signs out one of the
     * person's devices. False when it isn't theirs or is already signed out.
     */
    public function signOutDevice(int $personId, int $deviceId, ?User $actor = null): bool
    {
        $device = PersonDeviceQuery::create()->filterByPersonId($personId)->findPk($deviceId);

        return $device instanceof PersonDevice && $this->revoke($device, SignInReason::SIGNED_OUT, $actor);
    }

    /** Sign out forgets the device this session was kept on. */
    public function forgetSessionDevice(): void
    {
        $deviceId = PortalSessionStore::deviceId();
        $device = $deviceId === null ? null : PersonDeviceQuery::create()->findPk($deviceId);
        if ($device instanceof PersonDevice) {
            $this->revoke($device, SignInReason::SIGNED_OUT);
        }
    }

    /**
     * A new sign-in on this browser replaces whatever device cookie it held.
     * A token the device replaced longer ago than the grace means another
     * browser holds the device's newer token, so it is signed out as reused.
     */
    public function forgetToken(string $token): void
    {
        $hash = self::hash($token);
        $device = PersonDeviceQuery::create()
            ->filterByKind(self::KIND_BROWSER)
            ->findOneByTokenHash($hash);
        if ($device instanceof PersonDevice) {
            $this->revoke($device, SignInReason::REPLACED);

            return;
        }

        [$device, $replacedAt] = self::findReplaced($hash);
        if (!$device instanceof PersonDevice) {
            return;
        }
        match (DeviceTokenVerdict::of($device, $replacedAt, self::now(), self::lifetimeDays())) {
            DeviceTokenVerdict::REUSED => $this->signOutReused($device),
            DeviceTokenVerdict::GRACE, DeviceTokenVerdict::EXPIRED => $this->revoke($device, SignInReason::REPLACED),
            default => null,
        };
    }

    /** A session kept on a device ends once that device is signed out or removed. */
    public static function isSignedOut(int $deviceId): bool
    {
        return PersonDeviceQuery::create()
            ->filterById($deviceId)
            ->filterByRevokedAt(null, Criteria::ISNULL)
            ->count() === 0;
    }

    public static function recordUse(int $deviceId, DateTimeInterface $when): void
    {
        PersonDeviceQuery::create()
            ->filterById($deviceId)
            ->filterByRevokedAt(null, Criteria::ISNULL)
            ->update(['LastUsedAt' => $when->format(self::DB_TIME)]);
    }

    /**
     * A short browser and system label from the user agent, in names that need
     * no translation ("Chrome · macOS"). Null when neither is recognised.
     */
    public static function labelFor(string $userAgent): ?string
    {
        $has = static fn (string ...$needles): bool => array_filter($needles, static fn (string $needle): bool => str_contains($userAgent, $needle)) !== [];

        $browser = match (true) {
            $has('Edg/', 'EdgA/', 'EdgiOS/') => 'Edge',
            $has('OPR/', 'Opera') => 'Opera',
            $has('SamsungBrowser/') => 'Samsung Internet',
            $has('Firefox/', 'FxiOS/') => 'Firefox',
            $has('Chrome/', 'CriOS/', 'Chromium/') => 'Chrome',
            $has('Safari/') => 'Safari',
            default => null,
        };
        $system = match (true) {
            $has('iPhone') => 'iPhone',
            $has('iPad') => 'iPad',
            $has('Android') => 'Android',
            $has('CrOS') => 'ChromeOS',
            $has('Windows') => 'Windows',
            $has('Macintosh', 'Mac OS X') => 'macOS',
            $has('Linux') => 'Linux',
            default => null,
        };

        $label = implode(' · ', array_filter([$browser, $system]));

        return $label === '' ? null : $label;
    }

    /**
     * The values that sign a device out. Every token it replaced needs a live
     * device to sign in, so those stop too.
     *
     * @return array{RevokedAt: string}
     */
    public static function revokedValues(DateTimeInterface $when): array
    {
        return ['RevokedAt' => $when->format(self::DB_TIME)];
    }

    /**
     * When the device lifetime ends: its stored expiry, or sooner when the
     * church has since lowered the lifetime setting.
     */
    public static function expiryOf(PersonDevice $device, int $days): DateTimeImmutable
    {
        $stored = DateTimeImmutable::createFromInterface($device->getExpiresAt());
        $bySetting = DateTimeImmutable::createFromInterface($device->getCreatedAt())->modify(sprintf('+%d days', $days));

        return min($stored, $bySetting);
    }

    /**
     * A token the device already replaced. Within its grace it starts a
     * session without being replaced again; the browser already holds the
     * current token, so the result carries none for the cookie. After the
     * grace the device is signed out as reused.
     */
    private function resumeWithReplacedToken(string $hash): ?RememberedDeviceToken
    {
        [$device, $replacedAt] = self::findReplaced($hash);
        if (!$device instanceof PersonDevice) {
            return null;
        }
        $verdict = DeviceTokenVerdict::of($device, $replacedAt, self::now(), self::lifetimeDays());

        if ($verdict === DeviceTokenVerdict::GRACE && $this->startSession($device, self::AUDIT_PREVIOUS_TOKEN)) {
            return new RememberedDeviceToken((int) $device->getId(), null, self::expiryOf($device, self::lifetimeDays()));
        }
        if ($verdict === DeviceTokenVerdict::REUSED && !$this->signOutReused($device)) {
            $this->refuse($device, DeviceTokenVerdict::REVOKED);
        }
        if ($verdict === DeviceTokenVerdict::REVOKED || $verdict === DeviceTokenVerdict::EXPIRED) {
            $this->refuse($device, $verdict);
        }

        return null;
    }

    /**
     * The device a replaced token belongs to, and when it was replaced.
     *
     * @return array{0: PersonDevice|null, 1: DateTimeImmutable|null}
     */
    private static function findReplaced(string $hash): array
    {
        $replaced = PersonDeviceTokenQuery::create()->findPk($hash);
        $device = $replaced instanceof PersonDeviceToken ? $replaced->getDevice() : null;
        if (!$device instanceof PersonDevice || $device->getKind() !== self::KIND_BROWSER) {
            return [null, null];
        }

        return [$device, new DateTimeImmutable((string) $replaced->getReplacedAt(self::DB_TIME), new DateTimeZone('UTC'))];
    }

    /**
     * Replaces the device token and keeps the old one's hash, together or not
     * at all. False when the token was no longer current.
     */
    private function replaceToken(PersonDevice $device, string $hash, string $newToken, DateTimeImmutable $now): bool
    {
        $connection = Propel::getWriteConnection(PersonDeviceTableMap::DATABASE_NAME);
        $connection->beginTransaction();
        try {
            $spent = PersonDeviceQuery::create()
                ->filterById($device->getId())
                ->filterByTokenHash($hash)
                ->filterByRevokedAt(null, Criteria::ISNULL)
                ->update([
                    'TokenHash' => self::hash($newToken),
                    'LastUsedAt' => $now->format(self::DB_TIME),
                ], $connection);
            if ($spent === 1) {
                (new PersonDeviceToken())
                    ->setTokenHash($hash)
                    ->setDeviceId((int) $device->getId())
                    ->setReplacedAt(self::utcNow()->format(self::DB_TIME))
                    ->save($connection);
            }
            $connection->commit();
        } catch (Throwable $e) {
            $connection->rollBack();

            throw $e;
        }

        return $spent === 1;
    }

    /**
     * Signs out a device whose replaced token was used again. Only the request
     * that signs it out writes the audit and emails the member, so a device
     * sends one email. False when it was already signed out.
     */
    private function signOutReused(PersonDevice $device): bool
    {
        $now = self::now();
        $revoked = PersonDeviceQuery::create()
            ->filterById($device->getId())
            ->filterByRevokedAt(null, Criteria::ISNULL)
            ->update(self::revokedValues($now));
        if ($revoked !== 1) {
            return false;
        }

        // The owner as stored now: a person merge may have moved the device since it was read.
        $personId = (int) PersonDeviceQuery::create()->filterById($device->getId())->select('PersonId')->findOne();
        $label = $device->getLabel();
        $auditId = SignInAudit::record(SignInAuditEvent::DEVICE_TOKEN_REUSED, $personId, SignInMethod::DEVICE, detail: $label);
        SignInAudit::record(SignInAuditEvent::DEVICE_REMOVED, $personId, reason: SignInReason::DEVICE_TOKEN_REUSED, detail: $label);
        $this->sendReuseNotice($personId, $label, $now, $auditId);

        return true;
    }

    /**
     * A security notice about the member's own sign-in, so it goes out even
     * when the person is marked Do Not Email, as the passkey notice does.
     */
    private function sendReuseNotice(int $personId, ?string $label, DateTimeImmutable $signedOutAt, ?int $auditId): void
    {
        $person = PersonQuery::create()->findPk($personId);
        if (!$person instanceof Person || trim((string) $person->getEmail()) === '') {
            self::noteOnAudit($auditId, self::AUDIT_NO_EMAIL);

            return;
        }
        if (!(new RateLimiter(self::BUCKET_REUSE_NOTICE, self::REUSE_NOTICES_PER_PERSON_PER_DAY, self::DAY))->attempt((string) $personId)) {
            self::noteOnAudit($auditId, self::AUDIT_NOTICE_THROTTLED);

            return;
        }

        $address = RequestUtils::clientAddress();
        $ipAddress = filter_var($address, FILTER_VALIDATE_IP) === false ? null : $address;
        AfterResponse::defer(static function () use ($person, $label, $signedOutAt, $ipAddress, $auditId): void {
            $sent = false;
            try {
                $sent = MemberLanguage::inLanguageOf((int) $person->getId(), static fn (): bool => (new DeviceSignedOutEmail($person, $label, $signedOutAt, $ipAddress))->send());
            } catch (Throwable $e) {
                LoggerUtils::getAppLogger()->error('Could not send the remembered device notice', [
                    'personId' => (int) $person->getId(),
                    'exception' => $e->getMessage(),
                ]);
            }
            if (!$sent) {
                self::noteOnAudit($auditId, 'send_failed');
            }
        });
    }

    private static function noteOnAudit(?int $auditId, string $detail): void
    {
        if ($auditId !== null) {
            SignInAudit::setDetail($auditId, $detail);
        }
    }

    private function refuse(PersonDevice $device, DeviceTokenVerdict $verdict): void
    {
        SignInAudit::record(
            SignInAuditEvent::REFUSED,
            (int) $device->getPersonId(),
            SignInMethod::DEVICE,
            $verdict === DeviceTokenVerdict::EXPIRED ? SignInReason::DEVICE_EXPIRED : SignInReason::DEVICE_REMOVED,
            detail: $device->getLabel(),
        );
    }

    private function startSession(PersonDevice $device, ?string $auditDetail = null): bool
    {
        try {
            PortalSessionStarter::start((int) $device->getPersonId(), SignInMethod::DEVICE, auditDetail: $auditDetail);
        } catch (PortalSignInRefusedException $e) {
            $this->revoke($device, $e->reason);

            return false;
        }
        PortalSessionStore::setDeviceId((int) $device->getId());

        return true;
    }

    private function revoke(PersonDevice $device, SignInReason $reason, ?User $actor = null): bool
    {
        $revoked = PersonDeviceQuery::create()
            ->filterById($device->getId())
            ->filterByRevokedAt(null, Criteria::ISNULL)
            ->update(self::revokedValues(self::now()));
        if ($revoked !== 1) {
            return false;
        }

        SignInAudit::record(
            SignInAuditEvent::DEVICE_REMOVED,
            (int) $device->getPersonId(),
            reason: $reason,
            actorUserId: $actor === null ? null : (int) $actor->getId(),
            detail: $device->getLabel(),
        );

        return true;
    }

    private function removeOldDevices(DateTimeImmutable $now): void
    {
        $cutoff = $now->modify(sprintf('-%d days', self::KEEP_REMOVED_DAYS))->format(self::DB_TIME);
        PersonDeviceQuery::create()->filterByKind(self::KIND_BROWSER)->filterByExpiresAt($cutoff, Criteria::LESS_THAN)->delete();
        PersonDeviceQuery::create()->filterByKind(self::KIND_BROWSER)->filterByRevokedAt($cutoff, Criteria::LESS_THAN)->delete();
    }

    private static function newToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    private static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', DateTimeUtils::getConfiguredTimezone());
    }

    private static function utcNow(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    private static function formatTime(mixed $value): string
    {
        return $value instanceof DateTimeInterface ? DateTimeUtils::formatDate($value->format(self::DB_TIME), true) : '';
    }
}
