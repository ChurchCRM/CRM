<?php

namespace ChurchCRM\Service;

use ChurchCRM\Remote\CentralServices;
use ChurchCRM\Utils\InstallCache;
use ChurchCRM\Utils\LoggerUtils;

/**
 * Curated community-feedback topics for the "We Need Your Help" page.
 *
 * Items carry a stage: "voting" topics are open for votes on their
 * Discussion; "selected" topics are locked decisions being built and
 * link to their tracking issue instead. The page renders the two
 * stages as separate sections.
 *
 * The header badge and the page load this through GET /api/community-feedback.
 * The payload is cached install-wide (InstallCache) for CACHE_SECONDS:
 * the first call on any session fetches External/feedback.json and every
 * other user is served from that one fetch until it expires. Sign-in
 * does not call this. Installs never call the GitHub API. A failed
 * fetch returns (and caches) an empty list.
 */
class CommunityFeedbackService
{
    private const int MAX_ITEMS = 20;

    private const int CACHE_SECONDS = 300;

    private const string CACHE_NAME = 'community-feedback';

    private const string DISCUSSION_URL_PATTERN = '/^https:\/\/github\.com\/ChurchCRM\/CRM\/discussions\/\d+$/';

    private const string TRACKING_URL_PATTERN = '/^https:\/\/github\.com\/ChurchCRM\/CRM\/(issues|pull)\/\d+$/';

    /**
     * @return array{count: int, items: array<int, array{id: string, title: string, summary: string, category: string, discussionUrl: ?string, stage: string, trackingUrl: ?string, statusNote: ?string, expiresAt: ?string}>}
     */
    public static function getPayload(): array
    {
        $source = self::feedbackSource();
        $cached = InstallCache::get(self::CACHE_NAME, $source);
        if ($cached !== null && isset($cached['items']) && is_array($cached['items'])) {
            $items = self::validateItems($cached['items']);

            return ['count' => count($items), 'items' => $items];
        }

        // Legacy sessions populated before the install-wide cache still render.
        $legacy = $_SESSION['CommunityFeedbackCache'] ?? null;
        if (
            is_array($legacy)
            && isset($legacy['fetchedAt'], $legacy['items'])
            && is_array($legacy['items'])
            && (time() - (int) $legacy['fetchedAt']) < self::CACHE_SECONDS
        ) {
            $items = self::validateItems($legacy['items']);

            return ['count' => count($items), 'items' => $items];
        }

        $items = self::fetchRemoteItems();
        InstallCache::put(self::CACHE_NAME, ['items' => $items], self::CACHE_SECONDS, $source);

        return ['count' => count($items), 'items' => $items];
    }

    /**
     * Where community feedback is read from. When
     * CHURCHCRM_CENTRAL_SERVICES_FIXTURES is set, a feedback.json in that
     * directory stands in for the remote file (the same fixture pattern
     * as CHURCHCRM_PLUGIN_FIXTURES for the plugin registry), so the test
     * stack makes no outbound call. Production never sets it.
     */
    public static function feedbackSource(): string
    {
        $dir = getenv('CHURCHCRM_CENTRAL_SERVICES_FIXTURES');

        return $dir !== false && is_file($dir . '/feedback.json') ? $dir . '/feedback.json' : CentralServices::FEEDBACK_URL;
    }

    /**
     * @return array<int, array{id: string, title: string, summary: string, category: string, discussionUrl: ?string, stage: string, trackingUrl: ?string, statusNote: ?string, expiresAt: ?string}>
     */
    private static function fetchRemoteItems(): array
    {
        try {
            $url = self::feedbackSource();
            $context = stream_context_create(['http' => ['timeout' => 5]]);
            $contents = @file_get_contents($url, false, $context);
            if ($contents === false) {
                LoggerUtils::getAppLogger()->warning('Failed to fetch remote community feedback', ['url' => $url]);

                return [];
            }
            $data = json_decode($contents, true);
            if (!is_array($data) || !isset($data['items']) || !is_array($data['items'])) {
                LoggerUtils::getAppLogger()->warning('Malformed remote community feedback', ['url' => $url]);

                return [];
            }

            return self::validateItems($data['items']);
        } catch (\Exception $e) {
            LoggerUtils::getAppLogger()->warning('Error processing remote community feedback', ['error' => $e->getMessage()]);

            return [];
        }
    }

    /**
     * Keep only well-formed, unexpired topics: non-empty id/title/summary
     * and an expiresAt that is null or today or later. A voting topic
     * (stage absent or "voting") also needs a ChurchCRM Discussion URL;
     * a "selected" topic needs a ChurchCRM issue/PR tracking URL and a
     * non-empty status note, and its discussionUrl is ignored. Any other
     * stage drops the item. Dedupes by id and caps the combined list at
     * MAX_ITEMS.
     *
     * @param array<int, mixed> $items
     * @return array<int, array{id: string, title: string, summary: string, category: string, discussionUrl: ?string, stage: string, trackingUrl: ?string, statusNote: ?string, expiresAt: ?string}>
     */
    private static function validateItems(array $items): array
    {
        $validated = [];
        $seenIds = [];
        $today = date('Y-m-d');

        foreach ($items as $item) {
            if (is_object($item)) {
                $item = get_object_vars($item);
            }
            if (!is_array($item)) {
                continue;
            }

            $id = isset($item['id']) && is_string($item['id']) ? trim($item['id']) : '';
            $title = isset($item['title']) && is_string($item['title']) ? trim($item['title']) : '';
            $summary = isset($item['summary']) && is_string($item['summary']) ? trim($item['summary']) : '';
            if ($id === '' || $title === '' || $summary === '') {
                continue;
            }
            if (isset($seenIds[$id])) {
                continue;
            }

            $stage = $item['stage'] ?? 'voting';
            if (!is_string($stage)) {
                continue;
            }
            $stage = trim($stage);
            if ($stage !== 'voting' && $stage !== 'selected') {
                continue;
            }

            $discussionUrl = null;
            $trackingUrl = null;
            $statusNote = null;
            if ($stage === 'selected') {
                $trackingUrl = isset($item['trackingUrl']) && is_string($item['trackingUrl']) ? trim($item['trackingUrl']) : '';
                $statusNote = isset($item['statusNote']) && is_string($item['statusNote']) ? trim($item['statusNote']) : '';
                if ($trackingUrl === '' || $statusNote === '' || preg_match(self::TRACKING_URL_PATTERN, $trackingUrl) !== 1) {
                    continue;
                }
            } else {
                $discussionUrl = isset($item['discussionUrl']) && is_string($item['discussionUrl']) ? trim($item['discussionUrl']) : '';
                if ($discussionUrl === '' || preg_match(self::DISCUSSION_URL_PATTERN, $discussionUrl) !== 1) {
                    continue;
                }
            }

            $expiresAt = $item['expiresAt'] ?? null;
            if ($expiresAt !== null) {
                if (!is_string($expiresAt) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $expiresAt) !== 1 || $expiresAt < $today) {
                    continue;
                }
            }

            $seenIds[$id] = true;
            $validated[] = [
                'id' => $id,
                'title' => $title,
                'summary' => $summary,
                'category' => isset($item['category']) && is_string($item['category']) ? trim($item['category']) : '',
                'discussionUrl' => $discussionUrl,
                'stage' => $stage,
                'trackingUrl' => $trackingUrl,
                'statusNote' => $statusNote,
                'expiresAt' => $expiresAt,
            ];

            if (count($validated) >= self::MAX_ITEMS) {
                break;
            }
        }

        return $validated;
    }
}
