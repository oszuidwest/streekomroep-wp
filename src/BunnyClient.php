<?php

namespace Streekomroep;

use Exception;
use WP_Error;

class BunnyClient
{
    private static array $credentialsCache = [];

    private const array LIBRARY_FIELDS = [
        'tv' => ['bunny_cdn_library_id', 'bunny_cdn_hostname', 'bunny_cdn_api_key'],
        'fragmenten' => ['bunny_cdn_library_id_fragmenten', 'bunny_cdn_hostname_fragmenten', 'bunny_cdn_api_key_fragmenten'],
    ];

    public function __construct(private readonly BunnyCredentials $credentials)
    {
    }

    /** Looks up a library by its ID, or by name ('tv' or 'fragmenten'). */
    public static function getCredentials(int|string $library): ?BunnyCredentials
    {
        if (array_key_exists($library, self::$credentialsCache)) {
            return self::$credentialsCache[$library];
        }

        $fields = match (true) {
            is_int($library) => array_find(self::LIBRARY_FIELDS, fn ($fields) => $library == get_field($fields[0], 'option')),
            default => self::LIBRARY_FIELDS[$library] ?? null,
        };
        if (!$fields) {
            return self::$credentialsCache[$library] = null;
        }

        [$id, $hostname, $apiKey] = array_map(fn ($field) => get_field($field, 'option'), $fields);
        // Stored videos play without the API key; only requests to Bunny need it.
        return self::$credentialsCache[$library] = $id && $hostname ? new BunnyCredentials($id, $hostname, (string) $apiKey) : null;
    }

    public static function parseUrl(string $url): ?BunnyVideoId
    {
        if (preg_match('#^https://(?:iframe|player)\.mediadelivery\.net/play/(\d+)/([a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12})$#i', $url, $m)) {
            return new BunnyVideoId((int)$m[1], $m[2]);
        }

        return null;
    }

    /**
     * Returns the details of a video, also while Bunny still encodes it.
     *
     * A finished video comes from a copy that is refreshed after a day, or at once with $fresh.
     * An attempt without an answer keeps the copy for another month, for when Bunny is down.
     */
    public function fetchVideo(BunnyVideoId $id, bool $fresh = false): ?object
    {
        $key = 'zw_bunny_video_' . $id->libraryId . '_' . $id->videoId;
        [$copy, $refreshAt] = get_transient($key) ?: [null, 0];
        if ($refreshAt > time() && !$fresh) {
            return $copy;
        }

        if ($copy) {
            // This request asks Bunny. The others use the copy for up to a minute, also when Bunny fails.
            set_transient($key, [$copy, time() + MINUTE_IN_SECONDS], MONTH_IN_SECONDS);
        }

        // Bunny gets 10 seconds, not less: a page that gives up without a copy has no player, and a page cache can keep that page.
        $response = $this->request('https://video.bunnycdn.com/library/' . $id->libraryId . '/videos/' . $id->videoId, timeout: 10);
        $code = wp_remote_retrieve_response_code($response);
        $video = $code === 200 ? json_decode($response['body']) : null;
        if ($code !== 404 && !isset($video->status)) {
            error_log('No usable answer from Bunny for video ' . $id->videoId . ': ' . ($response instanceof WP_Error ? $response->get_error_message() : 'status ' . $code));
            return $copy;
        }

        // Only finished videos are cached, so one that Bunny still encodes shows as soon as it is ready.
        if ($video?->status !== Video::STATUS_FINISHED) {
            delete_transient($key);
            return $video;
        }

        $video = VideoCollection::prepareForStorage($video);
        set_transient($key, [$video, time() + DAY_IN_SECONDS], MONTH_IN_SECONDS);
        return $video;
    }

    /** Creates a video in this year's collection and signs its TUS upload for 24 hours. Returns null on failure. */
    public function createUpload(string $title): ?array
    {
        $response = $this->request('https://video.bunnycdn.com/library/' . $this->credentials->libraryId . '/videos', array_filter(['title' => $title, 'collectionId' => $this->collection(wp_date('Y'))]));
        $videoId = json_decode(wp_remote_retrieve_body($response))->guid ?? null;
        if (wp_remote_retrieve_response_code($response) !== 200 || !is_string($videoId)) {
            error_log('Bunny refused to create a video: ' . (is_wp_error($response) ? $response->get_error_message() : wp_remote_retrieve_body($response)));
            return null;
        }

        $expire = time() + DAY_IN_SECONDS;
        return [
            'headers' => [
                'LibraryId' => (string) $this->credentials->libraryId,
                'VideoId' => $videoId,
                'AuthorizationExpire' => (string) $expire,
                'AuthorizationSignature' => hash('sha256', $this->credentials->libraryId . $this->credentials->apiKey . $expire . $videoId),
            ],
            'title' => $title,
            'url' => 'https://player.mediadelivery.net/play/' . $this->credentials->libraryId . '/' . $videoId,
        ];
    }

    /** Moves a video to the Prullenbak collection, for cleanup by hand. It keeps playing. */
    public function trash(string $videoId): void
    {
        if ($collectionId = $this->collection('Prullenbak')) {
            $this->request('https://video.bunnycdn.com/library/' . $this->credentials->libraryId . '/videos/' . $videoId, ['collectionId' => $collectionId]);
        }
    }

    /** Returns the ID of the collection with this name, and creates it when missing. Editors file fragments by year. */
    private function collection(string $name): ?string
    {
        $url = 'https://video.bunnycdn.com/library/' . $this->credentials->libraryId . '/collections';
        $response = $this->request($url . '?search=' . rawurlencode($name));
        if (wp_remote_retrieve_response_code($response) !== 200) {
            return null;
        }

        $collection = array_find(json_decode(wp_remote_retrieve_body($response))->items ?? [], fn ($collection) => $collection->name === $name);
        return ($collection ?? json_decode(wp_remote_retrieve_body($this->request($url, ['name' => $name]))))->guid ?? null;
    }

    /** Returns the episodes per collection, and whether the list can be trusted: it matches Bunny's total and is not empty. */
    public function fetchEpisodes(): array
    {
        $url = 'https://video.bunnycdn.com/library/' . $this->credentials->libraryId . '/videos?itemsPerPage=1000&page=';
        $page = 0;
        $episodes = [];
        $seen = [];
        $totals = [];
        // A wrong total can truncate the list or keep it going forever. Stop at the first short page.
        do {
            $response = $this->request($url . ++$page, timeout: 10);
            if ($response instanceof WP_Error) {
                throw new Exception($response->get_error_message());
            }

            if ($response['response']['code'] !== 200) {
                throw new Exception('Error while fetching bunny data: ' . $response['body']);
            }

            $body = json_decode($response['body'], flags: JSON_THROW_ON_ERROR);
            $pageSize = filter_var($body->itemsPerPage ?? null, FILTER_VALIDATE_INT);
            if (!is_array($body->items ?? null) || $pageSize < 1 || count($body->items) > $pageSize) {
                throw new Exception('Invalid data returned by the Bunny API');
            }

            $totals[] = filter_var($body->totalItems ?? null, FILTER_VALIDATE_INT);
            foreach ($body->items as $video) {
                if (!is_string($video->guid ?? null) || isset($seen[$video->guid])) {
                    throw new Exception('Missing or repeated Bunny video ID');
                }
                $seen[$video->guid] = true;
                if (!empty($video->collectionId)) {
                    $episodes[$video->collectionId][] = VideoCollection::prepareForStorage($video);
                }
            }
        } while (count($body->items) === $pageSize);

        $complete = $episodes && array_all($totals, fn ($total) => $total === count($seen));
        return [$episodes, $complete];
    }

    private function request(string $url, ?array $json = null, int $timeout = 30): array|WP_Error
    {
        return wp_remote_request($url, [
            'method' => $json === null ? 'GET' : 'POST',
            'timeout' => $timeout,
            'headers' => [
                'AccessKey' => $this->credentials->apiKey,
                'accept' => 'application/json',
                'content-type' => 'application/json',
            ],
            'body' => $json === null ? null : wp_json_encode($json),
        ]);
    }
}
