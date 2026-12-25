<?php

/**
 * Tests that the episode sync follows Bunny, but removes nothing on an incomplete answer and writes nothing without a change.
 *
 * Run with: composer test:episode-sync
 */

namespace Timber {
    class Timber
    {
        public static function get_posts(array $args): array
        {
            return $GLOBALS['shows'];
        }
    }
}

namespace {
    define('ABSPATH', __DIR__ . '/../vendor/roots/wordpress-no-content/');
    define('WPINC', 'wp-includes');
    foreach (['compat', 'plugin', 'load', 'class-wp-error', 'functions', 'formatting', 'utf8'] as $file) {
        require_once ABSPATH . WPINC . '/' . $file . '.php';
    }
    require __DIR__ . '/../vendor/autoload.php';
    // A warning must fail the test, whatever display_errors is set to.
    set_error_handler(fn (int $errno, string $message) => throw new ErrorException($message, 0, $errno));
    ini_set('error_log', '/dev/null');

    const MINUTE_IN_SECONDS = 60;
    const ZW_TV_META_VIDEOS = 'bunny_data';

    // Shows 1 and 2 have collections a and b, show 3 has none.
    $shows = array_map(fn (int $id, string $collection) => new class ($id, $collection) {
        public function __construct(public int $ID, private string $collection)
        {
        }

        public function meta(string $name): string
        {
            return $this->collection;
        }
    }, [1, 2, 3], ['a', 'b', '']);
    [$library, $fault, $requests, $database, $writes, $resets, $purged] = [[], null, [], [], 0, 0, []];

    /** Bunny with two videos per page. $fault can change or replace an answer. */
    function wp_remote_request(string $url, array $args): mixed
    {
        global $library, $fault, $requests;
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $requests[] = $query + ['timeout' => $args['timeout']];
        if (count($requests) > 20) {
            throw new Error('the listing does not end');
        }

        $videos = array_values(array_filter($library, fn ($video) => in_array($query['collection'], ['', $video->collectionId], true)));
        $answer = (object) ['totalItems' => count($videos), 'items' => array_slice($videos, 2 * $query['page'] - 2, 2)];
        $answer = $fault ? $fault($answer, $query) : $answer;
        return $answer instanceof stdClass ? ['response' => ['code' => 200], 'body' => json_encode($answer)] : $answer;
    }

    function get_field(string $name, string $post_id): int|string
    {
        return $name === 'bunny_cdn_library_id' ? 1 : 'x';
    }

    function get_post_meta(int $id, string $key = '', bool $single = false): mixed
    {
        global $database;
        return $key ? unserialize($database[$id]) : [ZW_TV_META_VIDEOS => [$database[$id]]];
    }

    /** Strips slashes and returns false when the database row stays the same, like WordPress. */
    function update_post_meta(int $id, string $key, mixed $value): bool
    {
        global $database, $writes;
        $writes++;
        $old = $database[$id];
        $database[$id] = serialize(wp_unslash($value));
        return $database[$id] !== $old;
    }

    // With an object cache, set_transient() ends up here.
    wp_using_ext_object_cache(true);
    function wp_cache_set(string $name, mixed $value, string $group, int $expiration): bool
    {
        $GLOBALS['resets'] += (int) str_starts_with($name, 'zw_tv_gemist_');
        return true;
    }

    add_action('zw_cacheman_purge_post', function (int $id) {
        $GLOBALS['purged'][] = $id;
    });
    require __DIR__ . '/../lib/episode_sync.php';

    // 'a2 b1*' is video 2 of collection a and video 1 of collection b, with an edited title.
    $parse = fn (string $list) => array_map(fn (string $video) => (object) [
        'guid' => substr($video, 0, 2),
        'title' => str_ends_with($video, '*') ? 'Nieuw' : 'Aflevering',
        'views' => rand(),
        'collectionId' => $video[0],
    ], array_filter(explode(' ', $list)));
    $serialize = fn (array $videos) => serialize(array_map(Streekomroep\VideoCollection::prepareForStorage(...), $videos));
    $print = fn (string $row) => implode(' ', array_map(fn ($video) => $video->guid . ($video->title === 'Nieuw' ? '*' : ''), unserialize($row)));

    $on = fn (string $collection, int $page, callable $change) => fn ($answer, $query) => $query['collection'] === $collection && (int) $query['page'] === $page ? $change($answer) : $answer;
    $empty = function ($answer) {
        $answer->items = [];
        return $answer;
    };
    $serverError = fn () => ['response' => ['code' => 500], 'body' => '{}'];
    $count = fn (int $difference) => function ($answer) use ($difference) {
        $answer->totalItems += $difference;
        return $answer;
    };
    $withoutCollections = function ($answer, $query) {
        if ($query['collection'] === '') {
            $answer->items = array_map(fn ($video) => array_diff_key((array) $video, ['collectionId' => 0]), $answer->items);
        }
        return $answer;
    };
    $change = fn (string $list) => function ($answer) use ($list, $parse) {
        // The next page and later lists show the new library.
        $GLOBALS['library'] = $parse($list);
        return $answer;
    };

    $full = 'a3 b2 a2 x1 b1 a1';
    $before = ['a3 a2 a1', 'b2 b1'];
    $cases = [
        // name => [stored before, library, fault, stored after, purged shows, writes, requests]
        'nothing changed' => [$before, $full, null, $before, [], 0, 3],
        'new video' => [['a2 a1', 'b2 b1'], $full, null, $before, [1], 1, 3],
        'edited title' => [$before, 'a3 b2 a2 x1 b1* a1', null, ['a3 a2 a1', 'b2 b1*'], [2], 1, 3],
        'deleted video' => [$before, 'a3 b2 x1 b1 a1', null, ['a3 a1', 'b2 b1'], [1], 1, 4],
        'moved video' => [['a3 a2 a1', 'b2'], 'a3 b2 x1 b1 a1', null, ['a3 a1', 'b2 b1'], [1, 2], 2, 4],
        'emptied collection' => [$before, 'a3 a2 x1 a1', null, ['a3 a2 a1', ''], [2], 1, 3],
        'empty first page' => [$before, $full, $on('', 1, $empty), $before, [], 0, 4],
        'empty later page' => [$before, $full, $on('', 2, $empty), $before, [], 0, 5],
        'every answer empty with a total of zero' => [$before, $full, fn () => (object) ['totalItems' => 0, 'items' => []], $before, [], 0, 1],
        'error on the last page' => [['a2 a1', 'b2 b1'], $full, $on('', 3, $serverError), ['a2 a1', 'b2 b1'], [], 0, 3],
        'timeout' => [['a2 a1', 'b2 b1'], $full, fn () => new WP_Error('http_request_failed', 'timed out'), ['a2 a1', 'b2 b1'], [], 0, 1],
        'no collection IDs in the library' => [$before, $full, $withoutCollections, $before, [], 0, 6],
        // A total that stays one too high or too low does not stop the sync.
        'library total too high' => [['a2 a1', 'b3 b2 b1'], $full, fn ($answer, $query) => $query['collection'] ? $answer : $count(1)($answer), $before, [1, 2], 2, 5],
        'every total too high' => [['a2 a1', 'b3 b2 b1'], $full, $count(1), ['a3 a2 a1', 'b3 b2 b1'], [1], 1, 6],
        'library total too low' => [['a2 a1', 'b2 b1'], $full, fn ($answer, $query) => $query['collection'] ? $answer : $count(-1)($answer), $before, [1], 1, 3],
        // The library changes right after the first page.
        'upload between two pages' => [$before, $full, $on('', 1, $change('a4 ' . $full)), $before, [], 0, 4],
        'deletion between two pages' => [$before, $full, $on('', 1, $change('b2 a2 x1 b1 a1')), ['a2 a1', 'b2 b1'], [1], 1, 5],
        'own list fails after a deletion' => [$before, 'a4 b2 a2 x1 b1 a1', $on('a', 1, $serverError), ['a3 a2 a1 a4', 'b2 b1'], [1], 1, 4],
        'deletion between two pages of the own list' => [['a4 a3 a2 a1', 'b2 b1'], 'a4 a3 b2 b1 a1', $on('a', 1, $change('a3 b2 b1 a1')), ['a4 a3 a2 a1', 'b2 b1'], [], 0, 5],
    ];

    $failures = [];
    foreach ($cases as $name => [$stored, $now, $fault, $after, $expectedPurges, $expectedWrites, $expectedRequests]) {
        $database = [1 => $serialize($parse($stored[0])), $serialize($parse($stored[1])), 'a:0:{}'];
        [$library, $requests, $writes, $resets, $purged] = [$parse($now), [], 0, 0, []];
        try {
            zw_project_cron();
            $actual = [[$print($database[1]), $print($database[2])], $purged, $writes, count($requests)];
        } catch (Error $exception) {
            $actual = $exception->getMessage();
        }

        $expected = [$after, $expectedPurges, $expectedWrites, $expectedRequests];
        if ($actual !== $expected || $resets !== count($expectedPurges)) {
            $failures[] = sprintf('%s: expected %s, got %s with %d catch-up resets', $name, json_encode($expected), json_encode($actual), $resets);
        }
    }

    [$library, $fault, $requests, $database] = [$parse($full), null, [], [1 => 'a:0:{}', 'a:0:{}', 'a:0:{}']];
    zw_project_cron();
    if ($database[1] !== $serialize($parse('a3 a2 a1'))) {
        $failures[] = 'stored value: expected a plain list in the order of Bunny, got ' . $database[1];
    }
    if ($requests[0]['itemsPerPage'] !== '1000' || $requests[0]['timeout'] > 20) {
        $failures[] = 'request: expected 1000 items in at most 20 seconds, got ' . json_encode($requests[0]);
    }

    $client = new Streekomroep\BunnyClient(new Streekomroep\BunnyCredentials(1, 'x', 'x'));
    $requests = [];
    $client->fetchCollection('b', microtime(true) + 4.5);
    try {
        $client->fetchCollection('b', microtime(true) - 1);
    } catch (Exception) {
        // Expected: after the deadline there are no more requests.
    }
    if (array_column($requests, 'timeout') !== [5]) {
        $failures[] = 'deadline: expected one request with a timeout of 5 seconds, got ' . json_encode(array_column($requests, 'timeout'));
    }

    if ($failures) {
        fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
        exit(1);
    }

    echo 'OK: the episode sync follows Bunny, keeps episodes on an incomplete answer and only writes changes' . PHP_EOL;
}
