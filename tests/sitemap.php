<?php

/**
 * Covers the batched sitemaps: Yoast's query gets the IDs it would find itself, and any other query stays as it is.
 *
 * Run with: composer test:sitemap
 */

define('ABSPATH', __DIR__ . '/../vendor/roots/wordpress-no-content/');
define('WPINC', 'wp-includes');
foreach (['load', 'plugin', 'functions'] as $file) {
    require ABSPATH . WPINC . '/' . $file . '.php';
}
// A warning must fail the test, whatever display_errors is set to.
set_error_handler(fn (int $errno, string $message) => throw new ErrorException($message, 0, $errno));

// phpcs:disable PSR1.Classes.ClassDeclaration.MissingNamespace, WordPress.WP.GlobalVariablesOverride.Prohibited -- WordPress core test double.
$wpdb = new class {
    public array $sorted_ids = [];
    public array $sorts = [];

    public function get_col(string $sql): array
    {
        $this->sorts[] = $sql;
        preg_match('/ LIMIT (\d+) OFFSET (\d+)$/', $sql, $match);

        return array_map(strval(...), array_slice($this->sorted_ids, (int) $match[2], (int) $match[1]));
    }
};
// phpcs:enable

$loaded = [];

function get_post(int $id): object
{
    return (object) ['post_content' => 'text <img class="wp-image-' . ($id + 20000) . ' size-large">'];
}

function get_post_thumbnail_id(int $id): int
{
    return $id === 1 ? 0 : $id + 10000;
}

function _prime_post_caches(array $ids, bool $terms = true, bool $meta = true): void
{
    $GLOBALS['loaded']['posts'][] = array_values($ids);
    if ($meta) {
        update_postmeta_cache($ids);
    }
}

function update_postmeta_cache(array $ids): void
{
    $GLOBALS['loaded']['meta'][] = array_values($ids);
}

function assert_same(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, $message . PHP_EOL);
        fwrite(STDERR, 'Expected: ' . var_export($expected, true) . PHP_EOL);
        fwrite(STDERR, 'Actual: ' . var_export($actual, true) . PHP_EOL);
        exit(1);
    }
}

// The query of Yoast SEO 27.7, with a filter of another plugin in it.
$sort = "\n\t\tSELECT wp_posts.ID\n\t\tFROM wp_posts\n\t\tWHERE wp_posts.post_type = 'post' AND wp_posts.ID NOT IN (SELECT post_id FROM hidden WHERE (level > 1))\n\t\tORDER BY wp_posts.post_modified ASC";
$yoast = fn (string $subquery): string => "\n\tSELECT l.ID, post_title, post_content\n\tFROM (" . $subquery . ")\n\to JOIN wp_posts l ON l.ID = o.ID\n";
$yoast_step = fn (int $count, int $offset): string => $yoast($sort . ' LIMIT ' . $count . ' OFFSET ' . $offset . "\n\t");

require __DIR__ . '/../lib/sitemap.php';

assert_same(false, has_filter('query'), 'Other pages must not have their queries checked.');
assert_same(' AND 1 = 1', apply_filters('wpseo_posts_where', ' AND 1 = 1', 'post'), 'The filter of another plugin was changed.');

// Steps of a whole sitemap, the start of the next one, a jump back, another step size, and the end of the list.
$wpdb->sorted_ids = range(5000, 2380);
$steps = [...array_map(fn (int $offset): array => [100, $offset, 1], range(0, 900, 100)), [100, 1000, 2], [100, 250, 3], [100, 350, 3], [300, 0, 4], [300, 300, 4], [300, 600, 4], [300, 900, 4], [100, 2600, 5]];
foreach ($steps as [$count, $offset, $sorts]) {
    $list = implode(',', array_slice($wpdb->sorted_ids, $offset, $count));
    $expected = $yoast('SELECT ID FROM wp_posts WHERE ID IN (' . $list . ') ORDER BY FIELD(ID,' . $list . ') LIMIT ' . $count);
    assert_same($expected, apply_filters('query', $yoast_step($count, $offset)), $count . ' posts from ' . $offset . ': wrong posts.');
    assert_same($sorts, count($wpdb->sorts), $count . ' posts from ' . $offset . ': wrong number of sorts.');
}
assert_same($sort . ' LIMIT 1000 OFFSET 0', $wpdb->sorts[0], 'The sort must be the one of Yoast, with the filters of other plugins.');

// What Yoast looks up: the posts, the meta of featured images, and the status and meta of images in the text.
$wpdb->sorted_ids = [1, 2];
$loaded = [];
apply_filters('query', $yoast_step(100, 0));
assert_same(['posts' => [[1, 2], [20001, 20002]], 'meta' => [[1, 2], [10002], [20001, 20002]]], $loaded, 'Posts or images were left to a lookup of their own.');

// A list of IDs can't be empty, or hold a post twice like the join of another plugin can.
foreach ([[], [7, 7, 8]] as $ids) {
    $wpdb->sorted_ids = $ids;
    assert_same($yoast_step(100, 0), apply_filters('query', $yoast_step(100, 0)), 'Yoast must run its own query.');
}

// Any other query stays as it is, also Yoast's own after a small change.
$wpdb->sorted_ids = [1, 2];
$wpdb->sorts = [];
$changes = [
    ['post_modified ASC', 'post_modified DESC'],
    ['post_modified ASC', 'post_modified ASC, wp_posts.ID ASC'],
    ['LIMIT 100 OFFSET 0', 'LIMIT 0, 100'],
    ['SELECT wp_posts.ID', 'SELECT wp_posts.ID , wp_posts.post_modified'],
    ['SELECT l.ID, post_title', 'SELECT l.ID, UPPER(post_title)'],
    ['SELECT l.ID', 'INSERT INTO copy SELECT l.ID'],
    ['FROM (' . "\n", 'FROM (SELECT wp_posts.ID FROM wp_posts WHERE wp_posts.ID = 1) x JOIN (' . "\n"],
    ['(level > 1)', "title LIKE '%)%'"],
    ['l.ID = o.ID', 'l.ID = o.ID WHERE l.ID > 5'],
];
foreach ($changes as [$from, $to]) {
    $sql = str_replace($from, $to, $yoast_step(100, 0));
    assert_same(true, $sql !== $yoast_step(100, 0), 'Nothing was changed: ' . $from);
    assert_same($sql, apply_filters('query', $sql), 'Another query was changed.');
}
assert_same([], $wpdb->sorts, 'Another query led to a sort.');

echo 'OK: Yoast gets the posts of a sitemap with one sort and no lookups per post, other queries stay as they are' . PHP_EOL;
