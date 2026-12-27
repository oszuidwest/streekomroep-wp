<?php

/**
 * Tests that the episode sync follows Bunny, protects existing episodes on an incomplete list and writes nothing without a change.
 *
 * Run with: composer test:episode-sync
 */

$core = __DIR__ . '/../vendor/roots/wordpress-no-content/wp-includes';
require_once $core . '/plugin.php';
require_once $core . '/class-wp-error.php';
require_once $core . '/formatting.php';
// Without ACF the bootstrap returns after declaring the theme functions.
require __DIR__ . '/../functions.php';
// A warning must fail the test. The sync catches an Exception and a TypeError, but not another Error.
set_error_handler(fn (int $errno, string $message) => throw new Error($message, $errno));
ini_set('error_log', '/dev/null');

const MINUTE_IN_SECONDS = 60;
const COLLECTIONS = ['a' => 'a1-23', 'b' => 'b4-56'];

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

function wp_timezone(): DateTimeZone
{
    return new DateTimeZone('Europe/Amsterdam');
}

function get_posts(array $args): array
{
    return $args === ['post_type' => 'tv', 'numberposts' => -1, 'update_post_term_cache' => false] ? [(object) ['ID' => 1], (object) ['ID' => 2], (object) ['ID' => 3]] : [];
}

/** Returns the rows as stored, which WordPress only does without a key. Show 1 has a pasted ID, show 2 a clean one and show 3 none. */
function get_post_meta(int $id, string $key = '', bool $single = false): array
{
    if ($key === ZW_TV_META_VIDEOS && $single) {
        return unserialize($GLOBALS['database'][$id]);
    }

    $location = [1 => [COLLECTIONS['a'] . '&orderBy=date#noscroll'], [COLLECTIONS['b']], ['']][$id];
    return ['tv_show_gemist_locatie' => $location, ZW_TV_META_VIDEOS => [$GLOBALS['database'][$id]]];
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
$withDatesAsList = function ($answer) {
    foreach ($answer->items as $video) {
        $video->metaTags = [['property' => 'description', 'value' => "---\nbroadcast_date: [2026, 12, 26]\n---\n"]];
    }

    return $answer;
};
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
    'numeric strings' => [$current, 'a3 b2 x1 b1', fn ($answer) => (object) ['totalItems' => '4', 'itemsPerPage' => '2', 'items' => $answer->items], ['a3', 'b2 b1'], [1], 3],
    'moved video' => [['a3 a2 b1', 'b2'], $full, null, $current, [1, 2], 3],
    'emptied collection' => [$current, 'a3 a2 x1', null, ['a3 a2', ''], [2], 2],
    'title with a backslash' => [$current, 'a3 b2 a2 x1 b1\\', null, $current, [], 3, [2]],
    'broadcast date that is a list' => [$old, $full, $withDatesAsList, $current, [1], 3],
    'timeout' => [$old, $full, fn () => new WP_Error('http_request_failed', 'timed out'), $old, [], 1],
    'error on the last page' => [$old, $full, $onLastPage(fn ($answer) => ['response' => ['code' => 500], 'body' => json_encode($answer)]), $old, [], 3],
    'invalid JSON' => [$old, $full, fn () => ['response' => ['code' => 200], 'body' => '<html>'], $old, [], 1],
    'answer without a list of videos' => [$old, $full, $withItems(null), $old, [], 1],
    'page size that is not a number' => [$old, $full, fn ($answer) => (object) (['itemsPerPage' => 'abc'] + (array) $answer), $old, [], 1],
    'empty last page' => [$old, $full, $onLastPage($withItems([])), $current, [1], 3],
    'same page every time' => [$old, $full, $withItems($parse('a3 b2')), $old, [], 2],
    'everything empty with a total of zero' => [$current, '', null, $current, [], 1],
    'total too high' => [$old, $full, $total(1), $current, [1], 3],
    'total too low, at the end of a page' => [$old, $full, $total(-1), $current, [1], 3],
    'one bad total, missing video in another show' => [$old, 'a3 b3 a2 x1 b2', $onLastPage($total(1)), $current, [1], 3],
    'wrong first total, correct last total' => [$old, 'a3 b3 a2 x1 b2', fn ($answer, $page) => $page === 1 ? $total(1)($answer) : $answer, $current, [1], 3],
    'upload between two pages' => [$old, $full, $changeTo('a4 ' . $full), $old, [], 2],
    'deletion between two pages' => [$old, $full, $changeTo('b2 a2 x1 b1'), $old, [], 3],
    'upload and deletion between two pages' => [$old, $full, $changeTo('a4 a3 b2 a2 x1'), $old, [], 2],
    'no collections in the answers' => [$old, 'x1 x2 x3 x4 x5', null, $old, [], 3],
];
foreach ($cases as $name => $case) {
    [$before, $now, $fault, $after, $changed, $expectedRequests] = $case;
    $database = $rows($before);
    [$library, $requests, $written, $purged, $resets] = [$parse($now), 0, [], [], 0];
    zw_project_cron();
    $actual = [$database, $written, $purged, $resets, $requests];
    $expected = [$rows($after), $case[6] ?? $changed, $changed, count($changed), $expectedRequests];
    if ($actual !== $expected) {
        fwrite(STDERR, $name . ': got ' . json_encode($actual) . PHP_EOL);
        exit(1);
    }
}

echo 'OK: the episode sync follows Bunny, keeps all episodes on an incomplete list and only writes changes' . PHP_EOL;
