<?php

/**
 * Tests that the episode sync follows Bunny, changes nothing on an incomplete list and writes nothing without a change.
 *
 * Run with: composer test:episode-sync
 */

namespace Timber {
    class Timber
    {
        public static function get_posts(array $args): array
        {
            return $args['post_type'] === 'tv' && $args['nopaging'] ? $GLOBALS['shows'] : [];
        }
    }
}

namespace {
    $core = __DIR__ . '/../vendor/roots/wordpress-no-content/wp-includes';
    require_once $core . '/plugin.php';
    require_once $core . '/class-wp-error.php';
    require_once $core . '/formatting.php';
    require __DIR__ . '/../vendor/autoload.php';
    // A warning must fail the test. The sync catches an Exception, but not an Error.
    set_error_handler(fn (int $errno, string $message) => throw new Error($message, $errno));
    ini_set('error_log', '/dev/null');

    const MINUTE_IN_SECONDS = 60;
    const ZW_TV_META_VIDEOS = 'bunny_data';

    const COLLECTIONS = ['a' => 'a1-23', 'b' => 'b4-56'];
    // Show 1 has a pasted ID, show 2 a clean one and show 3 none.
    $shows = array_map(fn (int $id, string $collection) => new class ($id, $collection) {
        public function __construct(public int $ID, private string $collection)
        {
        }

        public function meta(string $name): string
        {
            return $name === 'tv_show_gemist_locatie' ? $this->collection : '';
        }
    }, [1, 2, 3], [COLLECTIONS['a'] . '&orderBy=date#noscroll', COLLECTIONS['b'], '']);

    /** Bunny with two videos per page. $fault can change or replace an answer. */
    function wp_remote_request(string $url, array $args): mixed
    {
        global $library, $fault, $requests;
        $page = ++$requests;
        if ($url !== 'https://video.bunnycdn.com/library/1/videos?itemsPerPage=1000&page=' . $page || $args['timeout'] !== 10 || $page > 9) {
            throw new Error('unexpected request: ' . $url . ' with timeout ' . $args['timeout']);
        }

        $answer = (object) ['totalItems' => count($library), 'itemsPerPage' => 2, 'items' => array_slice($library, 2 * $page - 2, 2)];
        $answer = $fault ? $fault($answer, $page) : $answer;
        return $answer instanceof stdClass ? ['response' => ['code' => 200], 'body' => json_encode($answer)] : $answer;
    }

    function get_field(string $name, string $post_id): int|string
    {
        return $name === 'bunny_cdn_library_id' ? 1 : 'x';
    }

    /** Returns the rows as stored, which WordPress only does without a key. */
    function get_post_meta(int $id): array
    {
        return func_num_args() === 1 ? [ZW_TV_META_VIDEOS => [$GLOBALS['database'][$id]]] : [];
    }

    /** Strips slashes and returns false when the database row stays the same, like WordPress. */
    function update_post_meta(int $id, string $key, array $value): bool
    {
        global $database, $written;
        $written[] = $key === ZW_TV_META_VIDEOS ? $id : $key;
        [$old, $database[$id]] = [$database[$id], serialize(wp_unslash($value))];
        return $database[$id] !== $old;
    }

    function set_transient(string $name, mixed $value, int $expiration = 0): bool
    {
        $GLOBALS['resets'] += (int) str_starts_with($name, 'zw_tv_gemist_');
        return true;
    }

    add_action('zw_cacheman_purge_post', function (int $id) {
        $GLOBALS['purged'][] = $id;
    });
    require __DIR__ . '/../lib/episode_sync.php';

    // 'a2 b1* x1' is video 2 of collection a, video 1 of collection b with a star in its title, and a video without a collection.
    $parse = fn (string $list) => array_map(fn (string $video) => (object) [
        'guid' => substr($video, 0, 2),
        'title' => 'Aflevering' . substr($video, 2),
        'views' => rand(),
        'collectionId' => COLLECTIONS[$video[0]] ?? null,
    ], array_filter(explode(' ', $list)));
    $serialize = fn (string $list) => serialize(array_map(Streekomroep\VideoCollection::prepareForStorage(...), $parse($list)));
    $rows = fn (array $lists) => array_map($serialize, [1 => $lists[0], $lists[1], '']);

    $total = fn (int $difference) => function ($answer) use ($difference) {
        $answer->totalItems += $difference;
        return $answer;
    };
    $withItems = fn (?array $items) => fn ($answer) => (object) (['items' => $items] + (array) $answer);
    $onLastPage = fn (callable $replace) => fn ($answer, $page) => $page === 3 ? $replace($answer) : $answer;
    // The library changes right after the first page.
    $changeTo = fn (string $list) => function ($answer) use ($list, $parse) {
        $GLOBALS['library'] = $parse($list);
        return $answer;
    };
    $full = 'a3 b2 a2 x1 b1';
    $current = ['a3 a2', 'b2 b1'];
    $old = ['a2', 'b2 b1'];
    $cases = [
        // name => [stored before, library, fault, stored after, changed shows, requests, written shows if not the same]
        'nothing changed' => [$current, $full, null, $current, [], 3],
        'new video' => [$old, $full, null, $current, [1], 3],
        'edited title' => [$current, 'a3 b2 a2 x1 b1*', null, ['a3 a2', 'b2 b1*'], [2], 3],
        'deleted video, so the last page is full' => [$current, 'a3 b2 x1 b1', null, ['a3', 'b2 b1'], [1], 3],
        'moved video' => [['a3 a2 b1', 'b2'], $full, null, $current, [1, 2], 3],
        'emptied collection' => [$current, 'a3 a2 x1', null, ['a3 a2', ''], [2], 2],
        'title with a backslash' => [$current, 'a3 b2 a2 x1 b1\\', null, $current, [], 3, [2]],
        'timeout' => [$old, $full, fn () => new WP_Error('http_request_failed', 'timed out'), $old, [], 1],
        'error on the last page' => [$old, $full, $onLastPage(fn ($answer) => ['response' => ['code' => 500], 'body' => json_encode($answer)]), $old, [], 3],
        'answer without a list of videos' => [$old, $full, $withItems(null), $old, [], 1],
        'empty last page' => [$old, $full, $onLastPage($withItems([])), $old, [], 3],
        'same page every time' => [$old, $full, $withItems($parse('a3 b2')), $old, [], 2],
        'everything empty with a total of zero' => [$current, '', null, $current, [], 1],
        'total too high' => [$old, $full, $total(1), $old, [], 3],
        'total too low, at the end of a page' => [$old, $full, $total(-1), $old, [], 3],
        'upload between two pages' => [$old, $full, $changeTo('a4 ' . $full), $old, [], 2],
        'deletion between two pages' => [$old, $full, $changeTo('b2 a2 x1 b1'), $old, [], 2],
        'upload and deletion between two pages' => [$old, $full, $changeTo('a4 a3 b2 a2 x1'), $old, [], 2],
        'no collections in the answers' => [$old, 'x1 x2 x3 x4 x5', null, $old, [], 3],
    ];
    $failed = false;
    foreach ($cases as $name => $case) {
        [$before, $now, $fault, $after, $changed, $expectedRequests] = $case;
        $database = $rows($before);
        [$library, $requests, $written, $purged, $resets] = [$parse($now), 0, [], [], 0];
        do_action('zw_10mins');
        $actual = [$database, $written, $purged, $resets, $requests];
        $expected = [$rows($after), $case[6] ?? $changed, $changed, count($changed), $expectedRequests];
        if ($actual !== $expected) {
            $failed = true;
            fwrite(STDERR, $name . ': got ' . json_encode($actual) . PHP_EOL);
        }
    }

    if ($failed) {
        exit(1);
    }

    echo 'OK: the episode sync follows Bunny, keeps all episodes on an incomplete list and only writes changes' . PHP_EOL;
}
