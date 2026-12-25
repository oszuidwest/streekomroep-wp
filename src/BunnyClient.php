<?php

namespace Streekomroep;

use Exception;
use WP_Error;

class BunnyClient
{
    private const string PAUSE_PREFIX = 'zw_bunny_pause_';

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
     * Returns a video for a page, or null when there is nothing to play.
     *
     * Finished videos come from the cache for a day. The copy stays a month, so players keep working while Bunny is down.
     */
    public function cachedVideo(BunnyVideoId $id): ?object
    {
        [$video, $refreshAt] = get_transient(self::cacheKey($id)) ?: [null, 0];
        if ($refreshAt > time() || get_transient(self::PAUSE_PREFIX . $id->libraryId)) {
            return $video;
        }

        if ($video) {
            // This request asks Bunny. The others use the copy for another minute, also when Bunny fails.
            set_transient(self::cacheKey($id), [$video, time() + MINUTE_IN_SECONDS], MONTH_IN_SECONDS);
        }

        try {
            // Not shorter: a page that gives up has no player, and a page cache can keep that page.
            return $this->fetchVideo($id, 10);
        } catch (Exception $exception) {
            error_log('Failed to fetch Bunny video ' . $id->videoId . ': ' . $exception->getMessage());
            return $video;
        }
    }

    /** Asks Bunny for a video and updates the cache. Returns null when Bunny does not have it, throws when Bunny gives no usable answer. */
    public function fetchVideo(BunnyVideoId $id, int $timeout = 30): ?object
    {
        $response = $this->request('https://video.bunnycdn.com/library/' . $id->libraryId . '/videos/' . $id->videoId, timeout: $timeout);
        if ($response instanceof WP_Error) {
            // Without an answer, pages skip this library for a while instead of all waiting for the timeout.
            // An error status does not count: it comes quickly and can concern one video.
            set_transient(self::PAUSE_PREFIX . $id->libraryId, 1, 30);
            throw new Exception($response->get_error_message());
        }

        $code = wp_remote_retrieve_response_code($response);
        $video = $code === 200 ? json_decode($response['body']) : null;
        if ($code !== 404 && !is_object($video)) {
            throw new Exception('Unusable answer from the Bunny API, status ' . $code);
        }

        // Only finished videos are cached, so one that Bunny still encodes shows as soon as it is ready.
        if (($video->status ?? null) === Video::STATUS_FINISHED) {
            set_transient(self::cacheKey($id), [VideoCollection::prepareForStorage($video), time() + DAY_IN_SECONDS], MONTH_IN_SECONDS);
        } else {
            delete_transient(self::cacheKey($id));
        }

        return $video;
    }

    /** Makes the next page ask Bunny again. The copy stays, for when Bunny is down. */
    public static function expireVideo(BunnyVideoId $id): void
    {
        if ($cached = get_transient(self::cacheKey($id))) {
            set_transient(self::cacheKey($id), [$cached[0], 0], MONTH_IN_SECONDS);
        }
    }

    private static function cacheKey(BunnyVideoId $id): string
    {
        return 'zw_bunny_video_' . $id->libraryId . '_' . $id->videoId;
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
            delete_transient(self::cacheKey(new BunnyVideoId($this->credentials->libraryId, $videoId)));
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

    public function fetchCollection(string $collectionId): array
    {
        $url = 'https://video.bunnycdn.com/library/' . $this->credentials->libraryId . '/videos';
        $query = [
            'itemsPerPage' => 100,
            'collection' => $collectionId,
        ];

        $page = 1;
        $data = [];
        while (true) {
            $query['page'] = $page;
            $response = $this->request($url . '?' . build_query($query));
            if ($response instanceof WP_Error) {
                throw new Exception($response->get_error_message());
            }

            if ($response['response']['code'] !== 200) {
                throw new Exception('Error while fetching bunny data: ' . $response['body']);
            }

            try {
                $body = json_decode($response['body'], flags: JSON_THROW_ON_ERROR);
            } catch (\JsonException $exception) {
                throw new Exception('Invalid JSON returned by the Bunny API', previous: $exception);
            }

            if (!is_object($body) || !isset($body->items, $body->totalItems) || !is_array($body->items)) {
                throw new Exception('Invalid data returned by the Bunny API');
            }

            array_push($data, ...$body->items);
            if (count($data) >= $body->totalItems) {
                break;
            }

            $page++;
        }

        return $data;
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
