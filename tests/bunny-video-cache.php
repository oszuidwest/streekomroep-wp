<?php

/**
 * Tests when pages, the media job and the Bunny Media panel ask Bunny for a video, and what they show while Bunny is down.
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
    use Streekomroep\Fragment;
    use Streekomroep\VideoRenderer;

    const MINUTE_IN_SECONDS = 60;
    const DAY_IN_SECONDS = 86400;
    const MONTH_IN_SECONDS = 2592000;
    ini_set('error_log', '/dev/null');

    $now = 1_000_000;
    $transients = $meta = $bunny = $events = [];
    $calls = 0;

    function get_field(string $name, string $post_id): string
    {
        return ['bunny_cdn_library_id' => '1', 'bunny_cdn_library_id_fragmenten' => '2'][$name] ?? 'https://cdn';
    }

    function get_transient(string $key): mixed
    {
        [$value, $expires] = $GLOBALS['transients'][$key] ?? [false, 0];
        return $expires >= $GLOBALS['now'] ? $value : false;
    }

    function set_transient(string $key, mixed $value, int $ttl): void
    {
        $GLOBALS['transients'][$key] = [$value, $GLOBALS['now'] + $ttl];
    }

    function delete_transient(string $key): void
    {
        unset($GLOBALS['transients'][$key]);
    }

    // $bunny holds an answer per video: 'timeout', a status code, 'invalid JSON', 'encoding' or the title of a finished video.
    function wp_remote_request(string $url, array $args): array|WP_Error
    {
        if ($args['timeout'] !== 10) {
            fwrite(STDERR, 'Expected a 10-second Bunny video timeout' . PHP_EOL);
            exit(1);
        }

        $GLOBALS['calls']++;
        $answer = $GLOBALS['bunny'][(int) substr($url, -12)];
        $answer = $answer instanceof Closure ? $answer() : $answer;
        $video = ['guid' => basename($url), 'title' => $answer, 'status' => $answer === 'encoding' ? 3 : 4, 'availableResolutions' => '720p'];
        return match (true) {
            $answer === 'timeout' => new WP_Error('http_request_failed', 'timed out'),
            is_int($answer) => ['code' => $answer, 'body' => '{}'],
            default => ['code' => 200, 'body' => $answer === 'invalid JSON' ? '<html>' : json_encode($video)],
        };
    }

    function wp_safe_remote_head(string $url, array $args): array
    {
        return ['code' => 200];
    }

    function wp_remote_retrieve_response_code(array|WP_Error $response): int|string
    {
        return is_array($response) ? $response['code'] : '';
    }

    function wp_remote_retrieve_header(array $response, string $name): string
    {
        return '1234';
    }

    function wp_cache_delete(int $id, string $group): void
    {
    }

    function get_post_meta(int $id, string $key, bool $single): string
    {
        return $GLOBALS['meta'][$key] ?? '';
    }

    function update_post_meta(int $id, string $key, string $value): void
    {
        $GLOBALS['meta'][$key] = $value;
    }

    function delete_post_meta(int $id, string $key): void
    {
        unset($GLOBALS['meta'][$key]);
    }

    // Keeps only events of ten minutes from now: sooner would keep asking a Bunny that is down.
    function wp_schedule_single_event(int $time, string $hook, array $args): void
    {
        if (round(($time - time()) / MINUTE_IN_SECONDS) === 10.0) {
            $GLOBALS['events'][] = [$hook, $args];
        }
    }

    function register_rest_route(string $namespace, string $route, array $endpoints): void
    {
        $GLOBALS['endpoint'] = $endpoints[0]['callback'];
    }

    $core = __DIR__ . '/../vendor/roots/wordpress-no-content/wp-includes';
    require __DIR__ . '/../vendor/autoload.php';
    require $core . '/plugin.php';
    require $core . '/class-wp-error.php';
    require $core . '/rest-api/class-wp-rest-request.php';
    require __DIR__ . '/../lib/fragment_media.php';
    require __DIR__ . '/../lib/fragment_editor.php';
    do_action('rest_api_init');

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
    $guid = fn (int $video) => sprintf('00000000-0000-4000-8000-%012d', $video);
    $url = fn (int $video, int $library = 1) => 'https://player.mediadelivery.net/play/' . $library . '/' . $guid($video);
    $view = fn (int $video, int $library = 1) => VideoRenderer::resolveVideo($url($video, $library))?->getName();
    $panel = function (int $video) use ($url, $endpoint) {
        $request = new WP_REST_Request();
        $request['url'] = $url($video);
        return $endpoint($request)['state'];
    };
    // Runs the media job for a fragment that has an enclosure of video $old, and returns whether it has one afterwards.
    $job = function (int $video, int $old, string $space = '') use ($guid, $url, &$meta) {
        $meta = ['fragment_type' => 'Video', 'fragment_url' => $url($video) . $space, 'enclosure' => 'https://cdn/' . $guid($old) . '/play_720p.mp4'];
        zw_fragment_sync_media(1);
        return isset($meta['enclosure']);
    };
    // Runs what the media job left in WP-Cron, and returns whether the fragment has an enclosure afterwards.
    $retry = function () use (&$events, &$meta) {
        foreach (array_splice($events, 0) as [$hook, $args]) {
            do_action_ref_array($hook, $args);
        }

        return isset($meta['enclosure']);
    };
    // Another visitor opens the page while the first one waits for Bunny.
    $busy = function () use ($view, &$bunny) {
        $bunny[1] = 'new';
        return 'new, the other visitor got ' . $view(1);
    };

    // Per step: the seconds since the previous one, the new answers of Bunny, the action, its result and the calls to Bunny.
    $steps = [
        'first view' => [0, [1 => 'old'], fn () => $view(1), 'old', 1],
        'within the day' => [DAY_IN_SECONDS - 1, [1 => $busy], fn () => $view(1), 'old', 0],
        'after a day' => [1, [], fn () => $view(1), 'new, the other visitor got old', 1],
        'deleted video' => [DAY_IN_SECONDS, [1 => 404], fn () => $view(1), null, 1],
        'deleted video, second view' => [0, [], fn () => $view(1), null, 1],
        'video that Bunny still encodes' => [0, [2 => 'encoding'], fn () => $view(2), 'encoding', 1],
        'encoded right after' => [0, [2 => 'ready'], fn () => $view(2), 'ready', 1],
        'panel' => [0, [2 => 'changed'], fn () => $panel(2), 'ready', 1],

        'same details from Bunny and from the copy' => [0, [8 => 'same'], fn () => VideoRenderer::resolveVideo($url(8)) == VideoRenderer::resolveVideo($url(8)), true, 1],

        'second copy' => [0, [3 => 'copy'], fn () => $view(3), 'copy', 1],
        'outage, copy due' => [MONTH_IN_SECONDS - 1, [2 => 'timeout', 3 => 'timeout', 4 => 'timeout'], fn () => $view(2), 'changed', 1],
        'outage, next copy due' => [0, [], fn () => $view(3), 'copy', 0],
        'outage, other library' => [0, [2 => 'other'], fn () => $view(2, 2), 'other', 1],
        'outage, panel with a copy' => [0, [], fn () => $panel(3), 'unknown', 1],
        'outage, no copy' => [30, [], fn () => $view(4), null, 0],
        'after the pause' => [1, [4 => 'back'], fn () => $view(4), 'back', 1],

        'broken video' => [30, [5 => 500], fn () => $view(5), null, 1],
        'broken video, second view' => [0, [], fn () => $view(5), null, 1],
        'healthy video beside it' => [0, [6 => 'healthy'], fn () => $view(6), 'healthy', 1],
        'copy due, empty object' => [DAY_IN_SECONDS, [6 => 200], fn () => $view(6), 'healthy', 1],
        'copy due, status 500' => [DAY_IN_SECONDS, [6 => 500], fn () => $view(6), 'healthy', 1],
        'still within the minute' => [MINUTE_IN_SECONDS - 1, [], fn () => $view(6), 'healthy', 0],
        'copy due, invalid JSON' => [1, [6 => 'invalid JSON'], fn () => $view(6), 'healthy', 1],
        'copy renewed by the last attempt' => [MONTH_IN_SECONDS - 1, [], fn () => $view(6), 'healthy', 1],
        'expired copy' => [MONTH_IN_SECONDS + 1, [], fn () => $view(6), null, 1],

        'media job' => [0, [7 => 'ready'], fn () => $job(7, 7), true, 1],
        'media job during an outage' => [0, [7 => 'timeout'], fn () => $job(7, 7), true, 1],
        'retry, still an outage' => [0, [], $retry, true, 1],
        'retry, video deleted' => [0, [7 => 404], $retry, false, 1],
        'no retry left' => [0, [], $retry, false, 0],
        'media job during an outage, space behind the link' => [0, [7 => 'timeout'], fn () => $job(7, 7, ' '), true, 1],
        'media job for a replaced video during an outage' => [0, [7 => 'timeout'], fn () => $job(7, 1), false, 1],
        'media job, deleted video' => [0, [7 => 404], fn () => $job(7, 7), false, 1],
    ];
    foreach ($steps as $name => [$seconds, $answers, $do, $expected, $expectedCalls]) {
        $now += $seconds;
        $bunny = $answers + $bunny;
        $calls = 0;
        $actual = $do();
        if ($actual !== $expected || $calls !== $expectedCalls) {
            fprintf(STDERR, "%s: expected %s after %d calls, got %s after %d\n", $name, json_encode($expected), $expectedCalls, json_encode($actual), $calls);
            exit(1);
        }
    }

    echo 'OK: Bunny videos come from the cache for a day, keep playing during an outage and show as soon as they are encoded' . PHP_EOL;
}
