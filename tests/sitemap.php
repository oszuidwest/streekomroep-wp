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
    return (object) ['ID' => $id, 'post_content' => 'text <img class="wp-image-' . ($id + 20000) . ' size-large">'];
}

function get_post_thumbnail_id(object $post): int
{
    return $post->ID + 10000;
}

function _prime_post_caches(array $ids, bool $terms = true, bool $meta = true): void
{
    assert_same(false, $terms, 'A sitemap has no use for terms.');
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
$sort = "SELECT wp_posts.ID\n\t\tFROM wp_posts\n\t\tWHERE wp_posts.post_type = 'post' AND wp_posts.ID NOT IN (SELECT post_id FROM hidden WHERE (level > 1))\n\t\tORDER BY wp_posts.post_modified ASC";
$yoast = fn (string $subquery): string => "\n\tSELECT l.ID, post_title, post_content\n\tFROM (\n\t\t" . $subquery . "\n\t)\n\to JOIN wp_posts l ON l.ID = o.ID\n";
$yoast_step = fn (int $offset): string => $yoast($sort . ' LIMIT 100 OFFSET ' . $offset);

require __DIR__ . '/../lib/sitemap.php';

assert_same(false, has_filter('query'), 'Other pages must not have their queries checked.');
assert_same(' AND 1 = 1', apply_filters('wpseo_posts_where', ' AND 1 = 1', 'post'), 'The filter of another plugin was changed.');

// Steps of a whole sitemap, the start of the next one, a jump back, and the end of the list.
$wpdb->sorted_ids = range(5000, 2380);
foreach (array_fill_keys(range(0, 900, 100), 1) + [1000 => 2, 250 => 3, 2600 => 4] as $offset => $sorts) {
    $list = implode(',', array_slice($wpdb->sorted_ids, $offset, 100));
    $expected = $yoast('SELECT ID FROM wp_posts WHERE ID IN (' . $list . ') ORDER BY FIELD(ID,' . $list . ') LIMIT 100');
    assert_same($expected, apply_filters('query', $yoast_step($offset)), 'Wrong posts from ' . $offset . '.');
    assert_same($sorts, count($wpdb->sorts), 'Wrong number of sorts at ' . $offset . '.');
}
assert_same($sort . ' LIMIT 1000 OFFSET 0', $wpdb->sorts[0], 'The sort must be the one of Yoast, with the filters of other plugins.');

// What Yoast looks up: the posts, the meta of featured images, and the status and meta of images in the text.
$wpdb->sorted_ids = [1, 2, 3];
$loaded = [];
apply_filters('query', $yoast($sort . ' LIMIT 2 OFFSET 0'));
assert_same(['posts' => [[1, 2], [20001, 20002]], 'meta' => [[1, 2], [10001, 10002, 20001, 20002]]], $loaded, 'Posts or images were left to a lookup of their own.');

// Past the last post there are no IDs for the list.
assert_same($yoast_step(3), apply_filters('query', $yoast_step(3)), 'Yoast must run its own query.');

// A sort that is not the one Yoast has now would give other posts, so that query stays as it is.
foreach ([['modified ASC', 'modified ASC, wp_posts.ID ASC'], ['SELECT wp_posts.ID', 'SELECT wp_posts.ID, wp_posts.post_title'], ['SELECT l.ID', 'INSERT INTO copy SELECT l.ID']] as [$from, $to]) {
    $sql = str_replace($from, $to, $yoast_step(0));
    assert_same($sql, apply_filters('query', $sql), 'Another query was changed.');
}

echo 'OK: Yoast gets the posts of a sitemap with one sort and no lookups per post, other queries stay as they are' . PHP_EOL;
