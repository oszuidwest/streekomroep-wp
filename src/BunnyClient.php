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

    public static function getCredentials(int $libraryId): ?BunnyCredentials
    {
        if (array_key_exists($libraryId, self::$credentialsCache)) {
            return self::$credentialsCache[$libraryId];
        }

        $fields = null;
        if ($libraryId === ZW_BUNNY_LIBRARY_TV || $libraryId == get_field(self::LIBRARY_FIELDS['tv'][0], 'option')) {
            $fields = self::LIBRARY_FIELDS['tv'];
        } elseif ($libraryId === ZW_BUNNY_LIBRARY_FRAGMENTS || $libraryId == get_field(self::LIBRARY_FIELDS['fragmenten'][0], 'option')) {
            $fields = self::LIBRARY_FIELDS['fragmenten'];
        }

        if (!$fields) {
            self::$credentialsCache[$libraryId] = null;
            return null;
        }

        [$id, $hostname, $apiKey] = array_map(fn ($field) => get_field($field, 'option'), $fields);
        // Stored videos play without the API key; only requests to Bunny need it.
        $credentials = $id && $hostname ? new BunnyCredentials($id, $hostname, (string) $apiKey) : null;

        self::$credentialsCache[$libraryId] = $credentials;

        return $credentials;
    }

    public static function parseUrl(string $url): ?BunnyVideoId
    {
        if (preg_match('#^https://(?:iframe|player)\.mediadelivery\.net/play/(\d+)/([a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12})$#i', $url, $m)) {
            return new BunnyVideoId((int)$m[1], $m[2]);
        }

        return null;
    }

    public function fetchVideo(BunnyVideoId $id): ?object
    {
        $response = $this->request('https://video.bunnycdn.com/library/' . $id->libraryId . '/videos/' . $id->videoId);
        if ($response instanceof WP_Error) {
            return null;
        }

        if ($response['response']['code'] !== 200) {
            return null;
        }

        try {
            $video = json_decode($response['body'], flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            error_log('Invalid JSON returned by the Bunny API: ' . $exception->getMessage());
            return null;
        }

        return is_object($video) ? $video : null;
    }

    /**
     * Creates an empty video and signs its upload to Bunny's TUS endpoint for a day, so the
     * browser can send the file without the API key. Returns null when Bunny refuses.
     */
    public function createUpload(string $title): ?array
    {
        $response = $this->request('https://video.bunnycdn.com/library/' . $this->credentials->libraryId . '/videos', ['title' => $title]);
        $videoId = json_decode(wp_remote_retrieve_body($response))->guid ?? null;
        if (wp_remote_retrieve_response_code($response) !== 200 || !is_string($videoId)) {
            error_log('Bunny refused to create a video: ' . (is_wp_error($response) ? $response->get_error_message() : wp_remote_retrieve_body($response)));
            return null;
        }

        $expire = time() + DAY_IN_SECONDS;
        return [
            'libraryId' => $this->credentials->libraryId,
            'videoId' => $videoId,
            'title' => $title,
            'expire' => $expire,
            'signature' => hash('sha256', $this->credentials->libraryId . $this->credentials->apiKey . $expire . $videoId),
            'url' => 'https://player.mediadelivery.net/play/' . $this->credentials->libraryId . '/' . $videoId,
        ];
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

    /**
     * Sends a GET, or a POST when there is a JSON body.
     *
     * @return array|WP_Error
     */
    private function request(string $url, ?array $json = null)
    {
        return wp_remote_request($url, [
            'method' => $json === null ? 'GET' : 'POST',
            'timeout' => 30,
            'headers' => [
                'AccessKey' => $this->credentials->apiKey,
                'accept' => 'application/json',
                'content-type' => 'application/json',
            ],
            'body' => $json === null ? null : wp_json_encode($json),
        ]);
    }
}
