<?php

/**
 * Tests the cached lookup of a single Bunny video: freshness, outages, broken videos and the fragment enclosure.
 *
 * Run with: composer test:bunny-video-cache
 */

namespace Timber {
    class Timber
    {
        public static function get_post(int $id): object
        {
            return $GLOBALS['fragment'];
        }
    }
}

namespace Streekomroep {
    // A clock the test can move.
    function time(): int
    {
        return $GLOBALS['now'];
    }
}

namespace {
    require __DIR__ . '/../vendor/autoload.php';
    require __DIR__ . '/../vendor/roots/wordpress-no-content/wp-includes/plugin.php';
    require __DIR__ . '/../vendor/roots/wordpress-no-content/wp-includes/class-wp-error.php';

    use Streekomroep\BunnyClient;
    use Streekomroep\Fragment;
    use Streekomroep\VideoRenderer;

    const MINUTE_IN_SECONDS = 60;
    const DAY_IN_SECONDS = 86400;
    const MONTH_IN_SECONDS = 2592000;
    ini_set('error_log', '/dev/null');

    $now = 1_000_000;
    $transients = [];
    $meta = [];
    // Per GUID: a title for a finished video, or another answer from $answer below.
    $bunny = [];
    $calls = [];

    function get_field(string $name, string $post_id): mixed
    {
        return ['bunny_cdn_library_id' => 1, 'bunny_cdn_hostname' => 'https://tv', 'bunny_cdn_library_id_fragmenten' => 2, 'bunny_cdn_hostname_fragmenten' => 'https://frag'][$name] ?? 'key';
    }

    function get_transient(string $key): mixed
    {
        [$value, $expires] = $GLOBALS['transients'][$key] ?? [false, 0];
        return $expires > $GLOBALS['now'] ? $value : false;
    }

    function set_transient(string $key, mixed $value, int $ttl): void
    {
        $GLOBALS['transients'][$key] = [$value, $GLOBALS['now'] + $ttl];
    }

    function delete_transient(string $key): void
    {
        unset($GLOBALS['transients'][$key]);
    }

    function wp_remote_request(string $url, array $args): array|WP_Error
    {
        $guid = basename($url);
        $GLOBALS['calls'][] = $guid;
        $answer = $GLOBALS['bunny'][$guid] ?? 404;
        if ($answer instanceof Closure) {
            $answer = $answer();
        }

        $video = fn (int $status, string $title) => json_encode(['guid' => $guid, 'title' => $title, 'status' => $status, 'length' => 60, 'width' => 16, 'height' => 9, 'availableResolutions' => '720p']);
        return match (true) {
            $answer === 'timeout' => new WP_Error('http_request_failed', 'timed out'),
            $answer === 'invalid JSON' => ['code' => 200, 'body' => '<html>'],
            $answer === 'encoding' => ['code' => 200, 'body' => $video(3, 'encoding')],
            is_int($answer) => ['code' => $answer, 'body' => '{}'],
            is_array($answer) => ['code' => 200, 'body' => json_encode($answer)],
            default => ['code' => 200, 'body' => $video(4, $answer)],
        };
    }

    function wp_remote_retrieve_response_code(array|WP_Error $response): int|string
    {
        return is_array($response) ? $response['code'] : '';
    }

    function wp_remote_retrieve_body(array|WP_Error $response): string
    {
        return is_array($response) ? $response['body'] : '';
    }

    function wp_json_encode(mixed $data): string
    {
        return json_encode($data);
    }

    // The MP4 on the CDN.
    function wp_safe_remote_head(string $url, array $args): array
    {
        return ['code' => 200, 'body' => ''];
    }

    function wp_remote_retrieve_header(array $response, string $name): string
    {
        return '1234';
    }

    function wp_cache_delete(int $id, string $group): void
    {
    }

    function get_post_meta(int $id, string $key, bool $single): mixed
    {
        return $GLOBALS['meta'][$key] ?? '';
    }

    function update_post_meta(int $id, string $key, mixed $value): bool
    {
        $GLOBALS['meta'][$key] = $value;
        return true;
    }

    function delete_post_meta(int $id, string $key): bool
    {
        unset($GLOBALS['meta'][$key]);
        return true;
    }

    require __DIR__ . '/../lib/fragment_media.php';

    $guid = fn (int $n) => sprintf('00000000-0000-4000-8000-%012d', $n);
    $url = fn (int $n, int $library = 1) => 'https://player.mediadelivery.net/play/' . $library . '/' . $guid($n);
    $shown = fn (int $n, int $library = 1) => VideoRenderer::resolveVideo($url($n, $library))?->getName();
    $reset = function (array $answers) use ($guid) {
        $GLOBALS['transients'] = $GLOBALS['calls'] = $GLOBALS['bunny'] = [];
        foreach ($answers as $n => $answer) {
            $GLOBALS['bunny'][$guid($n)] = $answer;
        }
    };
    $failed = false;
    // Compares the result, and the number of calls to Bunny since the previous check.
    $check = function (string $name, mixed $expected, mixed $actual, int $expectedCalls) use (&$failed, &$calls) {
        if ($actual !== $expected || count($calls) !== $expectedCalls) {
            $failed = true;
            fprintf(STDERR, "%s: expected %s after %d calls, got %s after %d\n", $name, json_encode($expected), $expectedCalls, json_encode($actual), count($calls));
        }
        $calls = [];
    };

    $reset([1 => 'old']);
    $check('first view', 'old', $shown(1), 1);
    $bunny[$guid(1)] = 'new';
    $now += DAY_IN_SECONDS - 1;
    $check('within the day', 'old', $shown(1), 0);
    $now += 1;
    // Another visitor arrives while the first one still waits for Bunny.
    $bunny[$guid(1)] = function () use ($shown, $guid, &$during) {
        $GLOBALS['bunny'][$guid(1)] = 'new';
        $during = $shown(1);
        return 'new';
    };
    $check('after a day', 'new', $shown(1), 1);
    $check('visitor during that refresh', 'old', $during, 0);
    $bunny[$guid(1)] = 'newest';
    BunnyClient::expireVideo(BunnyClient::parseUrl($url(1)));
    $check('after saving the article', 'newest', $shown(1), 1);
    $bunny[$guid(1)] = 404;
    $check('same GUID in the other library', null, $shown(1, 2), 1);
    $now += DAY_IN_SECONDS;
    $check('deleted video', null, $shown(1), 1);
    $check('deleted video, second view', null, $shown(1), 1);

    // A fragment got another video, and the old one moves to the Prullenbak collection.
    $reset([1 => 'replaced']);
    $bunny['collections?search=Prullenbak'] = ['items' => [['name' => 'Prullenbak', 'guid' => 'trash']]];
    $shown(1, 2);
    (new BunnyClient(BunnyClient::getCredentials('fragmenten')))->trash($guid(1));
    $calls = [];
    $check('replaced video', 'replaced', $shown(1, 2), 1);

    $reset([1 => 'cached', 2 => 'uncached']);
    $shown(1);
    $now += DAY_IN_SECONDS;
    $calls = [];
    $bunny[$guid(1)] = $bunny[$guid(2)] = 'timeout';
    $check('outage, copy at hand', 'cached', $shown(1), 1);
    $check('outage, second view', 'cached', $shown(1), 0);
    $check('outage, no copy', null, $shown(2), 0);
    $bunny[$guid(1)] = $bunny[$guid(2)] = 'back';
    $now += 30;
    $check('30 seconds later, no copy', 'back', $shown(2), 1);
    $now += 30;
    $check('a minute later, copy at hand', 'back', $shown(1), 1);
    $bunny[$guid(1)] = 'timeout';
    BunnyClient::expireVideo(BunnyClient::parseUrl($url(1)));
    $check('saving the article during an outage', 'back', $shown(1), 1);

    foreach ([500, 401, 'invalid JSON'] as $broken) {
        $reset([1 => $broken, 2 => 'healthy']);
        $check('broken video, ' . $broken, null, $shown(1), 1);
        $check('healthy video beside ' . $broken, 'healthy', $shown(2), 1);
        $bunny[$guid(2)] = $broken;
        $now += DAY_IN_SECONDS;
        $check('copy at hand, ' . $broken, 'healthy', $shown(2), 1);
        $check('copy at hand, second view, ' . $broken, 'healthy', $shown(2), 0);
    }

    $reset([1 => 'encoding']);
    $check('encoding', false, VideoRenderer::renderFromUrl($url(1)), 1);
    $bunny[$guid(1)] = 'ready';
    $check('ready right after', true, VideoRenderer::resolveVideo($url(1))?->isAvailable(), 1);
    $bunny[$guid(1)] = 'changed';
    $check('fresh lookup', 'changed', VideoRenderer::resolveVideo($url(1), true)?->getName(), 1);
    $check('page after a fresh lookup', 'changed', $shown(1), 0);

    // An outage must not remove the enclosure of the video a fragment has, but a replaced video takes its enclosure along.
    $fragment = new class extends Fragment {
        public function __construct()
        {
            $this->ID = 1;
        }

        public function raw_meta($field_name = '')
        {
            return get_post_meta(1, $field_name, true);
        }
    };
    $enclosure = fn (int $n) => 'https://tv/' . $guid($n) . "/play_720p.mp4\n1234\nvideo/mp4";
    foreach ([['ready', 1, 1], ['timeout', 1, 1], [500, 1, 1], [404, 1, null], ['timeout', 2, null], ['ready', 2, 1]] as [$answer, $old, $expected]) {
        $reset([1 => $answer]);
        $meta = ['fragment_type' => 'Video', 'fragment_url' => $url(1), 'enclosure' => $enclosure($old)];
        zw_fragment_sync_media(1);
        $check('enclosure of video ' . $old . ', answer ' . $answer, $expected ? $enclosure($expected) : null, $meta['enclosure'] ?? null, 1);
    }

    if ($failed) {
        exit(1);
    }

    echo 'OK: Bunny videos come from the cache for a day, keep playing during an outage and show as soon as they are encoded' . PHP_EOL;
}
