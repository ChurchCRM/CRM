<?php

namespace ChurchCRM\Remote;

/**
 * Hardcoded URLs for ChurchCRM maintainer-managed remote services.
 *
 * These are NOT user-configurable — they are set by the ChurchCRM
 * maintainers and shipped with the software. All URLs point to files
 * on the `External` orphan branch of ChurchCRM/CRM so maintainers
 * can push updates without requiring an install upgrade.
 *
 * ── HOW TO UPDATE THE HOSTED FILES ───────────────────────────────────
 *
 * 1. Check out the External branch as a worktree:
 *
 *      git fetch origin External
 *      git worktree add /tmp/crm-external External
 *      cd /tmp/crm-external
 *
 * 2. Edit notifications.json  OR  approved-plugins.json
 *
 * 3. Commit and push:
 *
 *      git add notifications.json approved-plugins.json
 *      git commit -m "chore(external): describe your change"
 *      git push origin External
 *
 * Changes go live to ALL installs once the cached copy expires — no
 * deploy needed. Consumers cache fetches install-wide (InstallCache),
 * never per session, and sign-in performs no central-services fetch.
 * On the test stack CHURCHCRM_CENTRAL_SERVICES_FIXTURES points at local
 * notifications.json / feedback.json fixtures instead of these URLs.
 * ─────────────────────────────────────────────────────────────────────
 */
class CentralServices
{
    /**
     * Maintainer broadcast messages shown to all installs.
     *
     * JSON schema:
     * {
     *   "TTL": 300,
     *   "messages": [
     *     {
     *       "id":                   "unique-never-reuse",
     *       "title":                "Short title",
     *       "message":              "Body text",
     *       "type":                 "info|warning|danger|success",
     *       "icon":                 "tabler icon name, e.g. info-circle",
     *       "link":                 "https://...",
     *       "targetVersionPattern": "7.2.*  (or * for all versions)",
     *       "adminOnly":            false
     *     }
     *   ]
     * }
     */
    public const NOTIFICATIONS_URL = 'https://raw.githubusercontent.com/ChurchCRM/CRM/External/notifications.json';

    public const RELEASE_SUMMARY_URL = 'https://raw.githubusercontent.com/ChurchCRM/CRM/External/release-summary.json';

    /**
     * Curated community-feedback topics shown on the "We Need Your Help" page.
     *
     * Maintainers curate this list by hand — installs never call the GitHub
     * API. Updating this file on the External branch updates the ballot on
     * every install once its install-wide cache expires, with no release
     * required.
     *
     * An item's "stage" is "voting" (the default when absent) or
     * "selected". Voting items are open for votes on their Discussion.
     * Selected items are locked decisions being built: they carry no vote,
     * link to their tracking issue instead of a Discussion, and show a
     * short status note. When an RFC locks, its item moves from voting to
     * selected and its Discussion closes as Resolved.
     *
     * JSON schema:
     * {
     *   "TTL": 300,
     *   "items": [
     *     {
     *       "id":            "unique-never-reuse",
     *       "title":         "...",
     *       "summary":       "plain-language 1-2 sentences",
     *       "category":      "Feature Proposal|RFC Review",
     *       "stage":         "voting (default) | selected",
     *       "discussionUrl": "https://github.com/ChurchCRM/CRM/discussions/<n>  (voting items)",
     *       "trackingUrl":   "https://github.com/ChurchCRM/CRM/issues/<n>  (selected items)",
     *       "statusNote":    "short status, e.g. Being built now  (selected items)",
     *       "expiresAt":     "YYYY-MM-DD or null"
     *     }
     *   ]
     * }
     *
     * The 20-item cap is enforced by the consumer
     * (CommunityFeedbackService), not by this file, and counts both
     * stages together.
     */
    public const FEEDBACK_URL = 'https://raw.githubusercontent.com/ChurchCRM/CRM/External/feedback.json';

    /**
     * Registry of community plugins approved for URL-based install.
     * Adding an entry requires a maintainer-reviewed PR — see approved-plugins.json schema.
     */
    public const PLUGIN_REGISTRY_URL = 'https://raw.githubusercontent.com/ChurchCRM/CRM/External/approved-plugins.json';
}
