<?php

namespace ChurchCRM\Service;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\Emails\notifications\BirthdayEmail;
use ChurchCRM\model\ChurchCRM\Config;
use ChurchCRM\model\ChurchCRM\ConfigQuery;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\LoggerUtils;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Exception\PropelException;

class BirthdayEmailService
{
    /**
     * Config key holding the date (Y-m-d) birthday emails last went out.
     */
    private const string LAST_RUN_CONFIG_NAME = 'sLastBirthdayEmailRunDate';

    /**
     * Sends birthday greeting emails to everyone whose birthday is today,
     * if the feature is enabled and it has not already run today.
     *
     * Safe to call concurrently: the "already ran today" marker is claimed
     * atomically, so exactly one caller per day does the work and the rest
     * return without sending or throwing. Safe to call when the feature is
     * disabled (no-ops immediately).
     *
     * The guard is per-run, not per-recipient: an individual send that fails
     * is logged as a warning and is not retried by a later run today.
     *
     * @param \DateTimeImmutable|null $now the moment to treat as now; defaults to the current time
     */
    public static function run(?\DateTimeImmutable $now = null): void
    {
        if (!SystemConfig::getBooleanValue('bEnableBirthdayEmails')) {
            return;
        }

        $tz = DateTimeUtils::getConfiguredTimezone();
        $today = $now !== null ? $now->setTimezone($tz) : new \DateTimeImmutable('now', $tz);
        $todayString = $today->format('Y-m-d');

        // Claim the day before sending, so a crash cannot result in duplicate
        // emails and so concurrent timer-job requests cannot both send.
        if (!self::claimRunForToday($todayString)) {
            return;
        }

        $logger = LoggerUtils::getAppLogger();
        $sentCount = 0;
        $skippedCount = 0;
        $excludedCount = 0;

        // Same recipient rule as the member mailing list and cart email: no Needs Review people, no Inactive classifications.
        $people = PersonQuery::create()
            ->filterByActive()
            ->filterByBirthMonth((int) $today->format('n'))
            ->filterByBirthDay((int) $today->format('j'))
            ->find();

        $personIds = [];
        foreach ($people as $person) {
            $personIds[] = (int) $person->getId();
        }
        $doNotEmailSet = $personIds !== [] ? (new PersonService())->buildDoNotEmailSet($personIds) : [];

        foreach ($people as $person) {
            if (!self::canReceiveBirthdayEmail($person, $doNotEmailSet)) {
                $excludedCount++;
                continue;
            }

            $email = $person->getEmail();
            if (empty($email)) {
                $skippedCount++;
                continue;
            }

            try {
                $birthdayEmail = new BirthdayEmail([$email], $person);
                if ($birthdayEmail->send()) {
                    $sentCount++;
                } else {
                    $logger?->warning('BirthdayEmailService: failed to send', ['personId' => $person->getId(), 'error' => $birthdayEmail->getError()]);
                }
            } catch (\Exception $e) {
                $logger?->warning('BirthdayEmailService: exception while sending', ['personId' => $person->getId(), 'exception' => $e]);
            }
        }

        $logger?->info("BirthdayEmailService: sent {$sentCount} birthday email(s), skipped {$skippedCount} (no email on file), excluded {$excludedCount} (deceased, inactive, inactive family or Do Not Email)");
    }

    /**
     * Applies the exclusions the other mail paths use: no birthday email for
     * people who are deceased, deactivated, in a deactivated family or carry
     * the Do Not Email property.
     *
     * @param array<int, true> $doNotEmailSet person ids from PersonService::buildDoNotEmailSet()
     */
    public static function canReceiveBirthdayEmail(Person $person, array $doNotEmailSet): bool
    {
        if ($person->isDeceased() || !$person->isActive()) {
            return false;
        }

        $family = $person->getFamily();
        if ($family !== null && !$family->isActive()) {
            return false;
        }

        return !isset($doNotEmailSet[(int) $person->getId()]);
    }

    /**
     * Atomically claim today's birthday-email run.
     *
     * Returns true for exactly one caller per day. `runTimerJobs` fires on
     * every page load, so several requests routinely reach this point together;
     * a plain read-then-write collided on the `config_cfg` primary key and threw
     * an uncaught "Unable to execute INSERT statement" (issue #9727).
     *
     * Both paths below are single statements, so the database — not PHP —
     * decides the winner:
     *   - row present: a conditional UPDATE that only matches rows not already
     *     holding today's date; losers see zero affected rows.
     *   - row absent: the INSERT itself, whose primary key rejects the losers.
     *
     * `cfg_value` is nullable, and in SQL `NULL <> 'anything'` is UNKNOWN, not
     * TRUE — a bare `<>` filter would never match a NULL marker row and would
     * suppress birthday emails for good. The claim therefore matches
     * `cfg_value <> :today OR cfg_value IS NULL`, so a NULL marker is treated
     * like any other stale one and gets claimed.
     */
    private static function claimRunForToday(string $todayString): bool
    {
        $existing = ConfigQuery::create()->findOneByName(self::LAST_RUN_CONFIG_NAME);

        if ($existing !== null) {
            if ($existing->getValue() === $todayString) {
                return false;
            }

            // `_or()` merges both filters on cfg_value into one parenthesised
            // group: `cfg_name = :name AND (cfg_value <> :today OR cfg_value IS
            // NULL)`. A raw `where('cfg_value IS NULL OR cfg_value <> ?')` would
            // be appended without parentheses and bind as
            // `name = :name AND cfg_value IS NULL OR cfg_value <> :today`,
            // which updates every other config row.
            $affectedRows = ConfigQuery::create()
                ->filterByName(self::LAST_RUN_CONFIG_NAME)
                ->filterByValue($todayString, Criteria::NOT_EQUAL)
                ->_or()
                ->filterByValue(null, Criteria::ISNULL)
                ->update(['Value' => $todayString]);

            return $affectedRows > 0;
        }

        try {
            $config = new Config();
            $config->setName(self::LAST_RUN_CONFIG_NAME);
            $config->setValue($todayString);
            $config->save();
        } catch (PropelException $e) {
            // Another request inserted the marker between our read and our
            // write. Confirm that is what happened before standing down, so a
            // genuine database failure is still surfaced.
            $winner = ConfigQuery::create()->findOneByName(self::LAST_RUN_CONFIG_NAME);
            if ($winner !== null && $winner->getValue() === $todayString) {
                // The re-read cannot prove the failure was the primary-key
                // collision rather than, say, a dropped connection, so log the
                // swallowed exception: the outcome is safe either way, but a
                // genuine infrastructure failure must stay visible.
                LoggerUtils::getAppLogger()?->debug('BirthdayEmailService: another run claimed today first (insert failed with: ' . $e->getMessage() . ')');

                return false;
            }

            throw $e;
        }

        return true;
    }
}
