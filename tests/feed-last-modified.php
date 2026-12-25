<?php

/**
 * Tests that feed requests reuse the newest modified date, and see every change to a published post, also one made
 * while another request was still reading the posts. Core's own lookup runs against a double of the posts table.
 *
 * Run with: composer test:feed-last-modified
 */

define('ABSPATH', __DIR__ . '/../vendor/roots/wordpress-no-content/');
define('WPINC', 'wp-includes');
define('MINUTE_IN_SECONDS', 60);
foreach (['load', 'plugin', 'formatting', 'post', 'class-wp-post', 'cache', 'class-wp-object-cache'] as $file) {
    require_once ABSPATH . WPINC . '/' . $file . '.php';
}

$post_rows = [];
$scans = 0;
$after_scan = null;
// The options table, and the copy of it that a request reads when it starts.
$stored_options = [];
$options = [];

// phpcs:disable PSR1.Classes.ClassDeclaration.MissingNamespace, WordPress.WP.GlobalVariablesOverride.Prohibited -- WordPress core test double.
$wpdb = new class {
    public string $posts = 'wp_posts';

    public function escape_by_ref(string &$value): void
    {
    }

    public function get_var(string $query): ?string
    {
        global $post_rows, $scans, $after_scan;
        $scans++;
        preg_match('/^SELECT post_(date|modified)_gmt /', $query, $field);
        $dates = array_column(array_filter($post_rows, fn (array $post): bool => $post['status'] === 'publish'), $field[1]);
        $newest = $dates ? max($dates) : null;
        // Core reads the publication dates last.
        if ($after_scan && $field[1] === 'date') {
            [$change, $after_scan] = [$after_scan, null];
            request($change);
        }

        return $newest;
    }
};
$wp_post_types = [];
// phpcs:enable

// Core filters the registered post types on being public.
function wp_filter_object_list(): array
{
    return ['post'];
}

function get_option(string $name, mixed $default_value = false): mixed
{
    return $GLOBALS['options'][$name] ?? $default_value;
}

function update_option(string $name, mixed $value, ?bool $autoload = null): bool
{
    $GLOBALS['options'][$name] = $GLOBALS['stored_options'][$name] = $value;
    return true;
}

// Not autoloaded, so always read from the table.
function get_transient(string $name): mixed
{
    return $GLOBALS['stored_options']['_transient_' . $name] ?? false;
}

function set_transient(string $name, mixed $value, int $expiration = 0): bool
{
    $GLOBALS['stored_options']['_transient_' . $name] = $value;
    return true;
}

/** Runs a callback as a separate request, with its own copy of the options and its own object cache. */
function request(callable $callback): mixed
{
    global $options, $wp_object_cache;
    $outer = [$options, $wp_object_cache ?? null];
    $options = $GLOBALS['stored_options'];
    wp_cache_init();
    $result = $callback();
    [$options, $wp_object_cache] = $outer; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Back to the outer request.

    return $result;
}

function save_post(int $id, string $status, string $modified, ?string $date = null): void
{
    $old_status = $GLOBALS['post_rows'][$id]['status'] ?? 'new';
    $GLOBALS['post_rows'][$id] = ['status' => $status, 'modified' => $modified, 'date' => $date ?? $modified];
    do_action('transition_post_status', $status, $old_status, new WP_Post((object) ['ID' => $id, 'post_status' => $status]));
}

function check(string $name, string|false $expected_date, int $expected_scans): void
{
    $GLOBALS['scans'] = 0;
    $date = request(fn () => get_lastpostmodified('GMT'));
    if ([$date, $GLOBALS['scans']] !== [$expected_date, $expected_scans]) {
        fprintf(STDERR, "%s: expected %s with %d scans, got %s with %d\n", $name, json_encode($expected_date), $expected_scans, json_encode($date), $GLOBALS['scans']);
        exit(1);
    }
}

require __DIR__ . '/../lib/feed_last_modified.php';

[$t1, $t2, $t3, $t4, $t5] = array_map(fn (int $day): string => '2026-01-0' . $day . ' 12:00:00', range(1, 5));

$post_rows[1] = ['status' => 'publish', 'modified' => $t1, 'date' => $t1];
check('first request', $t1, 2);
check('second request', $t1, 0);

request(fn () => save_post(2, 'publish', $t2));
check('published', $t2, 2);
check('after published', $t2, 0);

request(fn () => save_post(3, 'draft', $t5));
check('draft saved', $t2, 0);

request(fn () => save_post(4, 'future', $t1, $t3));
request(fn () => save_post(4, 'publish', $t1, $t3));
check('scheduled post went live', $t3, 2);

request(fn () => save_post(4, 'trash', $t4, $t3));
check('newest post trashed', $t2, 2);

request(function () {
    $post = new WP_Post((object) ['ID' => 2, 'post_status' => 'publish']);
    unset($GLOBALS['post_rows'][2]);
    do_action('after_delete_post', 2, $post);
});
check('newest post deleted without the trash', $t1, 2);

// This request read the posts just before the change and stores its date just after it.
request(fn () => save_post(1, 'publish', $t2, $t1));
$after_scan = fn () => save_post(5, 'publish', $t4);
request(fn () => get_lastpostmodified('GMT'));
check('published while another request read the posts', $t4, 2);
check('after that', $t4, 0);

// Other callers keep core's own answer.
$scans = 0;
request(fn () => get_lastpostmodified('GMT', 'post'));
request(fn () => get_lastpostmodified('GMT', 'post'));
if ($scans !== 4) {
    fwrite(STDERR, "a request for one post type did not reach core\n");
    exit(1);
}

// A persistent object cache keeps core's own copy, so nothing may be stored next to it.
wp_using_ext_object_cache(true);
$before = $stored_options;
request(fn () => save_post(6, 'publish', $t5));
check('persistent object cache', $t5, 2);
if ($stored_options !== $before) {
    fwrite(STDERR, "options were written while a persistent object cache is in use\n");
    exit(1);
}

echo 'OK: feeds read the posts once per change and never keep a date from before a change' . PHP_EOL;
