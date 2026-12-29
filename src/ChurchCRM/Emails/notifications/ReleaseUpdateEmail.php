<?php

namespace ChurchCRM\Emails\notifications;

use ChurchCRM\Emails\BaseEmail;

class ReleaseUpdateEmail extends BaseEmail
{
    public function __construct(
        string $recipient,
        string $installed,
        string $latest,
        int $releasesBehind,
        ?string $published,
        array $releases,
        private readonly string $upgradeUrl,
    ) {
        parent::__construct([$recipient]);
        $this->mail->Subject = gettext('System Update Available');
        $lines = [
            sprintf(gettext('Your ChurchCRM is running version %1$s. The current release is %2$s.'), $installed, $latest),
            sprintf(gettext('Releases behind: %d'), $releasesBehind),
        ];
        if ($published !== null) {
            $age = (new \DateTimeImmutable($published))->diff(new \DateTimeImmutable('today'))->days;
            $lines[] = sprintf(gettext('Your version was released on %1$s (%2$d days ago).'), $published, $age);
        }
        $lines[] = gettext('ChurchCRM releases carry security and bug fixes.');
        foreach ($releases as $release) {
            if (version_compare($release['version'], $latest, '<=')) {
                $lines[] = '';
                $lines[] = $release['version'];
                foreach ($release['headlines'] as $headline) {
                    $lines[] = '- ' . $headline;
                }
            }
        }
        $lines[] = '';
        $lines[] = gettext('Release Notes') . ': https://github.com/ChurchCRM/CRM/releases';
        $lines[] = gettext('System Upgrade') . ': ' . $upgradeUrl;
        $this->mail->isHTML(false);
        $this->mail->Body = implode("\n", $lines);
    }

    public function getTokens(): array
    {
        return ['body' => $this->mail->Body];
    }

    protected function getFullURL(): string
    {
        return $this->upgradeUrl;
    }

    protected function getButtonText(): string
    {
        return gettext('System Upgrade');
    }
}
