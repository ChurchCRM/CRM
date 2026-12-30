<?php

namespace ChurchCRM\Portal;

use ChurchCRM\dto\ChurchMetaData;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonSignin;
use ChurchCRM\model\ChurchCRM\PersonSigninQuery;
use ChurchCRM\model\ChurchCRM\UserQuery;
use ChurchCRM\Portal\Auth\PortalSignInRules;
use ChurchCRM\Portal\Auth\SignInMethod;
use DateTimeImmutable;
use Psr\Http\Message\UriInterface;

/**
 * A member's calendar subscription: which of the shared calendars they want in
 * their own calendar app, and the address that feeds them (design §5.3,
 * "Subscribing").
 *
 * The shape of the thing
 * ----------------------
 * Two nullable columns on the person's sign-in row (`person_signin_psi`) hold
 * it; the release-day cutover moved them there from `user_usr` (member sign-in
 * design §12, §13):
 *
 *  - `psi_CalendarToken` — `sha256:` plus the SHA-256 of the feed token, as
 *    hex; the prefix lets the 7.9.0 upgrade tell converted rows apart. The token
 *    itself (32 random bytes as hex) is minted the first time a member saves a
 *    selection and rotated by "Reset link", and is handed to the member only
 *    then. NULL means this person has never asked for a feed, and no URL
 *    answers for it.
 *  - `psi_CalendarSelection` — a JSON array of the ids
 *    `PortalCalendarService::listChoices()` uses, in the `"<type>:<id>"` form
 *    (`"calendar:3"`, `"system:0"`).
 *
 * Security
 * --------
 * The token is a **bearer secret**. Anyone holding it can read every event on
 * the calendars the member selected, with no login — which is the point: a
 * calendar app cannot sign in. Three rules keep that bounded, and all three are
 * enforced here rather than at the edges:
 *
 *  1. **A feed can only ever narrow.** What it serves is the member's selection
 *     *intersected with the calendars the administrator currently shares*, so
 *     un-sharing a calendar in Admin → Member Portal empties it out of every
 *     member's feed on the next fetch, with nobody having to re-save anything.
 *  2. **A token names a feed, not a person.** Nothing but calendar events is
 *     reachable through it — no profile, no family, no name, not even whether
 *     the person may still sign in (`findByToken()` answers null for an unknown
 *     token and for a person who may no longer sign in alike).
 *  3. **It is never logged.** No method here writes the token to a log, and
 *     neither does the route: a feed URL in an application log would be the
 *     credential itself, sitting in a file the church's whole staff can read.
 */
class PortalCalendarSubscription
{
    /** 32 bytes of entropy, written as 64 hex characters. */
    private const int TOKEN_BYTES = 32;

    /** The stored selection's entry for the member's own serving dates. */
    private const string SERVING_KEY = 'serving:mine';

    private const string HASH_PREFIX = 'sha256:';

    /** The feed starts three months back, so a member's app keeps recent history. */
    private const int WINDOW_MONTHS_BACK = 3;

    /** …and runs eighteen months ahead, which covers next year's planning. */
    private const int WINDOW_MONTHS_AHEAD = 18;

    /**
     * The calendars this member may tick, each flagged with whether they have.
     *
     * Exactly the calendars the administrator shares with members: a choice
     * that is not on this list cannot be saved, and one that leaves it stops
     * being served even though the stored selection still names it.
     *
     * @return array<int, array{id: string, name: string, color: string, selected: bool}>
     */
    public static function choices(PersonSignin $state): array
    {
        $selected = self::selectionKeys($state);
        $nothingSaved = $selected === [];

        $choices = [];
        foreach (PortalCalendarService::listChoices() as $choice) {
            if (!$choice['visible']) {
                continue;
            }

            $id = self::id($choice['type'], $choice['id']);
            $choices[] = [
                'id' => $id,
                'name' => $choice['name'],
                'color' => $choice['colors']['background'],
                // Before a first save every shared calendar reads as ticked,
                // which is what the modal shows and what "subscribe to
                // everything" means to a member who just opened it.
                'selected' => $nothingSaved || isset($selected[$id]),
            ];
        }

        return $choices;
    }

    /**
     * The name a calendar app shows for the feed: the church's own name, so a
     * member with three churches' calendars can tell them apart.
     */
    public static function title(): string
    {
        $churchName = trim(ChurchMetaData::getChurchName());

        return $churchName === ''
            ? gettext('Church Calendar')
            : sprintf(
                /* Translators: %s is the church's name, e.g. "Main St. Cathedral Calendar". */
                gettext('%s Calendar'),
                $churchName
            );
    }

    /**
     * Store a member's selection, minting their token if this is the first time.
     *
     * @param array<int, mixed> $ids     the ids the member ticked
     * @param bool|null         $serving whether the feed carries the member's serving dates; null keeps the stored choice
     *
     * @return string|null the new token on a first save, null when the member already has one
     *
     * @throws PortalSelfServiceException when the selection is empty or names a calendar the portal does not share (400)
     */
    public static function save(PersonSignin $state, array $ids, ?bool $serving = null): ?string
    {
        $serving ??= self::servingSelected($state) && self::servingAvailable($state);
        if ($serving && !self::servingAvailable($state)) {
            throw new PortalSelfServiceException(gettext('Your serving dates cannot be added to this calendar.'));
        }

        $allowed = [];
        foreach (self::choices($state) as $choice) {
            $allowed[$choice['id']] = true;
        }

        $accepted = [];
        foreach ($ids as $id) {
            if (!is_string($id)) {
                throw new PortalSelfServiceException(gettext('Please choose calendars from the list.'));
            }

            $id = trim($id);
            if (!isset($allowed[$id])) {
                // Deliberately the same answer for "no such calendar" and "a
                // calendar the church does not share with members": a member
                // has no business learning which church calendars exist.
                throw new PortalSelfServiceException(
                    gettext('One of those calendars is not shared with members.')
                );
            }

            $accepted[$id] = true;
        }

        if ($accepted === [] && !$serving) {
            throw new PortalSelfServiceException(
                gettext('Choose at least one calendar to subscribe to.')
            );
        }

        if ($serving) {
            $accepted[self::SERVING_KEY] = true;
        }

        $token = self::hasFeed($state) ? null : self::mintToken($state);

        $state->setCalendarSelection(json_encode(array_keys($accepted)));
        $state->save();

        return $token;
    }

    /**
     * Rotate the token, leaving the selection alone. The address a member
     * shared by accident stops answering the moment this returns.
     *
     * @return string the new token, the only time it is available
     */
    public static function reset(PersonSignin $state): string
    {
        $token = self::mintToken($state);
        $state->save();

        return $token;
    }

    /** Whether the member has a feed, that is, has saved a selection. */
    public static function hasFeed(PersonSignin $state): bool
    {
        return trim((string) $state->getCalendarToken()) !== '';
    }

    /**
     * The sign-in row a feed token belongs to, or null.
     *
     * One answer for every miss — no such token, a token that was rotated away,
     * and a person who may no longer sign in — because the caller turns them all
     * into the same 404 and must not be able to tell them apart.
     */
    public static function findByToken(string $token): ?PersonSignin
    {
        // A token is 64 hex characters. Refusing anything else before the query
        // keeps a probe with a megabyte of junk from reaching the database.
        if (preg_match('/^[0-9a-f]{64}$/', $token) !== 1) {
            return null;
        }

        $state = PersonSigninQuery::create()->filterByCalendarToken(self::hash($token))->findOne();

        return $state instanceof PersonSignin && self::maySignIn($state) ? $state : null;
    }

    /**
     * Design §12: a feed stops when its person may no longer sign in (§4): the
     * blocks for everyone, and the member rule while member sign-in is on,
     * except for a person with a staff account, who signs in without it. While
     * member sign-in is off, as it is after the upgrade, the rule (nothing
     * ticked at first) is not applied, so the feeds the upgrade copied keep
     * working. The email rule is not applied: here the token is the credential.
     */
    private static function maySignIn(PersonSignin $state): bool
    {
        $person = $state->getPerson();
        $memberRuleApplies = SystemConfig::getBooleanValue('bMemberSignIn')
            && !($person instanceof Person && UserQuery::create()->filterByPersonId($person->getId())->exists());

        return PortalSignInRules::refusalReason($person, $state, $memberRuleApplies ? SignInMethod::EMAIL_CODE : SignInMethod::STAFF) === null;
    }

    /**
     * The events this member's feed serves right now.
     *
     * The window is fixed rather than caller-controlled: a subscription URL has
     * no query string a calendar app would fill in, and a fixed window means
     * every fetch costs the same.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function events(PersonSignin $state, UriInterface $uri): array
    {
        $today = new DateTimeImmutable('today');
        $from = $today->modify('-' . self::WINDOW_MONTHS_BACK . ' months');
        $to = $today->modify('+' . self::WINDOW_MONTHS_AHEAD . ' months');

        $wanted = self::servedKeys($state);
        $events = $wanted === [] ? [] : PortalCalendarService::eventsBetween($from, $to, $wanted, externalFeed: true);

        if (self::servingSelected($state) && self::servingAvailable($state)) {
            array_push($events, ...PortalServingFeed::events(
                (int) $state->getPersonId(),
                $from,
                $to,
                $uri->getHost(),
                self::absoluteUrl($uri, '/portal/volunteer/schedule')
            ));
        }

        return $events;
    }

    /**
     * The member's "My serving" choice, or null when it is not offered to them.
     *
     * @return array{selected: bool}|null
     */
    public static function servingChoice(PersonSignin $state): ?array
    {
        return self::servingAvailable($state) ? ['selected' => self::servingSelected($state)] : null;
    }

    private static function servingSelected(PersonSignin $state): bool
    {
        return isset(self::selectionKeys($state)[self::SERVING_KEY]);
    }

    private static function servingAvailable(PersonSignin $state): bool
    {
        return PortalServingFeed::isAvailableTo((int) $state->getPersonId());
    }

    /**
     * An absolute URL for a path on this installation.
     *
     * Built from the request rather than from `SystemURLs::getURL()` on purpose: a
     * member is told to paste this address into a phone, and the host they are
     * browsing on is the one that demonstrably reaches the server. The configured
     * canonical URL is often a bare domain that does not carry the port or the
     * hostname a church actually uses inside its own network.
     */
    public static function absoluteUrl(UriInterface $uri, string $path): string
    {
        $authority = $uri->getHost();
        $port = $uri->getPort();
        if ($port !== null && $port !== 80 && $port !== 443) {
            $authority .= ':' . $port;
        }

        return $uri->getScheme() . '://' . $authority . SystemURLs::getRootPath() . $path;
    }

    /**
     * The path a feed token answers on, relative to the installation root.
     */
    public static function feedPath(string $token): string
    {
        return '/api/public/portal-calendar/' . $token . '/calendar.ics';
    }

    /**
     * The composite id one calendar is known by, in the portal's API and in the
     * stored selection: the kind and the id, because a church calendar id and a
     * system calendar id are both small integers from different spaces.
     */
    public static function id(string $type, int $id): string
    {
        return $type . ':' . $id;
    }

    // ------------------------------------------------------------------ //

    /**
     * The stored selection as a set, without judging whether the calendars it
     * names are still shared — `choices()` is where that is decided.
     *
     * @return array<string, bool>
     */
    private static function selectionKeys(PersonSignin $state): array
    {
        $raw = $state->getCalendarSelection();
        $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            return [];
        }

        $keys = [];
        foreach ($decoded as $entry) {
            if (is_string($entry) && $entry !== '') {
                $keys[$entry] = true;
            }
        }

        return $keys;
    }

    /**
     * What the feed is actually allowed to serve: the member's selection
     * narrowed to the calendars that are shared with members *now*.
     *
     * This is the intersection rule, and it is why un-sharing a calendar takes
     * effect immediately everywhere. A member who has never saved a selection
     * has no feed at all, so "nothing saved" is an empty set here rather than
     * the "everything" that `choices()` shows in the modal.
     *
     * @return array<string, bool>
     */
    private static function servedKeys(PersonSignin $state): array
    {
        $selected = self::selectionKeys($state);
        if ($selected === []) {
            return [];
        }

        $served = [];
        foreach (PortalCalendarService::listChoices() as $choice) {
            if (!$choice['visible']) {
                continue;
            }
            $id = self::id($choice['type'], $choice['id']);
            if (isset($selected[$id])) {
                $served[$id] = true;
            }
        }

        return $served;
    }

    /** Give the member a new token; only its hash is kept. */
    private static function mintToken(PersonSignin $state): string
    {
        $token = bin2hex(random_bytes(self::TOKEN_BYTES));
        $state->setCalendarToken(self::hash($token));

        return $token;
    }

    private static function hash(string $token): string
    {
        return self::HASH_PREFIX . hash('sha256', $token);
    }
}
