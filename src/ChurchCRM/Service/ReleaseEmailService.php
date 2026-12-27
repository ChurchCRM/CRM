<?php

namespace ChurchCRM\Service;

use ChurchCRM\dto\ChurchCRMRelease;
use ChurchCRM\dto\ChurchMetaData;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Emails\notifications\ReleaseUpdateEmail;
use ChurchCRM\model\ChurchCRM\Config;
use ChurchCRM\model\ChurchCRM\ConfigQuery;
use ChurchCRM\Utils\ChurchCRMReleaseManager;
use ChurchCRM\Utils\LoggerUtils;
use ChurchCRM\Utils\VersionUtils;
use Propel\Runtime\Exception\PropelException;

class ReleaseEmailService
{
    public const STATE_CONFIG = 'sReleaseEmailState';
    private const WAIT_SECONDS = 7 * 86400;

    public static function run(): void
    {
        if (!self::isProductionInstall() || !self::emailEnabled()) {
            return;
        }

        $installed = ltrim(VersionUtils::getInstalledVersion(), 'vV');
        $latest = ChurchCRMReleaseManager::getLatestRelease();
        if ($latest === null || !version_compare((string) $latest, $installed, '>')) {
            return;
        }

        (new self())->remind($installed, (string) $latest, time());
    }

    public static function recordAvailableVersion(string $installed, string $latest): void
    {
        if (!version_compare($latest, ltrim($installed, 'vV'), '>') || !self::isProductionInstall()) {
            return;
        }
        try {
            $service = new self();
            $stored = $service->readState();
            $state = json_decode($stored ?? '', true) ?? [];
            if (($state['version'] ?? '') !== $latest) {
                $service->recordFirstSeen($stored, $state, $latest, time());
            }
        } catch (\Throwable $e) {
            LoggerUtils::getAppLogger()->warning('Could not record release reminder timing', ['error' => $e->getMessage()]);
        }
    }

    private static function isProductionInstall(): bool
    {
        return TelemetryService::installProfile() === 'production'
            && !TelemetryService::isKnownDemoHost((string) parse_url(SystemURLs::getURL(), PHP_URL_HOST));
    }

    private static function emailEnabled(): bool
    {
        return SystemConfig::getBooleanValue('bReleaseUpdateEmails')
            && SystemConfig::isEmailEnabled()
            && filter_var(ChurchMetaData::getChurchEmail(), FILTER_VALIDATE_EMAIL) !== false;
    }

    /**
     * @param array<string, mixed> $state
     */
    private function recordFirstSeen(?string $stored, array $state, string $latest, int $now): void
    {
        $state['version'] = $latest;
        $state['firstSeen'] = $now;
        $this->saveState($stored, $state);
    }

    protected function remind(string $installed, string $latest, int $now): void
    {
        if (!version_compare($latest, $installed, '>')) {
            return;
        }

        $stored = $this->readState();
        $state = json_decode($stored ?? '', true) ?? [];
        if (($state['version'] ?? '') !== $latest) {
            $this->recordFirstSeen($stored, $state, $latest, $now);
            return;
        }

        if ($now - (int) ($state['firstSeen'] ?? $now) < self::WAIT_SECONDS
            || version_compare($state['lastEmailedVersion'] ?? '0.0.0', $latest, '>=')
            || !self::emailEnabled()) {
            return;
        }

        $recipients = $this->adminEmails();
        if ($recipients === []) {
            return;
        }

        // Claim before SMTP so concurrent cron and web jobs cannot send duplicates.
        $state['lastEmailedVersion'] = $latest;
        if ($this->saveState($stored, $state)) {
            $this->send($recipients, $installed, $latest);
        }
    }

    protected function readState(): ?string
    {
        return ConfigQuery::create()->filterByName(self::STATE_CONFIG)->select('Value')->findOne();
    }

    protected function saveState(?string $previous, array $state): bool
    {
        $value = json_encode($state, JSON_THROW_ON_ERROR);
        if ($previous !== null) {
            return ConfigQuery::create()->filterByName(self::STATE_CONFIG)->filterByValue($previous)->update(['Value' => $value]) > 0;
        }

        try {
            (new Config())->setName(self::STATE_CONFIG)->setValue($value)->save();
        } catch (PropelException $e) {
            if ($this->readState() === null) {
                throw $e;
            }
            return false;
        }
        return true;
    }

    protected function adminEmails(): array
    {
        $addresses = [];
        $owners = new OwnerService();
        $owner = $owners->current();
        foreach ([...($owner?->canSignIn() ? [$owner] : []), ...$owners->candidates()] as $admin) {
            $address = trim((string) $admin->getEmail());
            if (filter_var($address, FILTER_VALIDATE_EMAIL)) {
                $addresses[strtolower($address)] = $address;
            }
        }
        return array_values($addresses);
    }

    protected function send(array $recipients, string $installed, string $latest): void
    {
        ChurchCRMReleaseManager::refreshReleaseSummary();
        $summary = ChurchCRMReleaseManager::getCachedReleaseSummary($installed);
        $releases = ChurchCRMReleaseManager::getReleasesAhead($installed);
        $versions = array_map(static fn (ChurchCRMRelease $release): string => (string) $release, $releases);
        $versions = array_merge($versions, array_column($summary['releases'] ?? [], 'version'));
        $versions = array_filter($versions, static fn (string $version): bool => version_compare($version, $latest, '<='));
        $versions[] = $latest;
        $count = count(array_unique($versions));
        $published = ChurchCRMReleaseManager::getCachedReleaseDate($installed)
            ?? ChurchCRMReleaseManager::getReleaseByVersion($installed)?->getPublishedDate();
        $upgradeUrl = SystemURLs::getURL() . '/admin/system/upgrade';
        foreach ($recipients as $address) {
            try {
                $email = new ReleaseUpdateEmail($address, $installed, $latest, $count, $published, $summary['releases'] ?? [], $upgradeUrl);
                if (!$email->send()) {
                    LoggerUtils::getAppLogger()->warning('Release update email failed', ['version' => $latest]);
                }
            } catch (\Throwable $e) {
                LoggerUtils::getAppLogger()->warning('Release update email failed', ['version' => $latest, 'error' => $e->getMessage()]);
            }
        }
    }
}
