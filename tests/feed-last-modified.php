<?php

/**
 * Tests that every change to a published post that a feed can show moves the date in the feed headers, and that
 * nothing else does.
 *
 * Run with: composer test:feed-last-modified
 */

define('ABSPATH', __DIR__ . '/../vendor/roots/wordpress-no-content/');
define('WPINC', 'wp-includes');
foreach (['load', 'plugin', 'class-wpdb', 'post', 'class-wp-post'] as $file) {
    require_once ABSPATH . WPINC . '/' . $file . '.php';
}

$options = [];

// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WordPress core test double.
$wp_post_types = [
    'post' => (object) ['publicly_queryable' => true, '_builtin' => true, 'public' => true],
    'oembed_cache' => (object) ['publicly_queryable' => false, '_builtin' => true, 'public' => false],
];

function get_option(string $name): mixed
{
    return $GLOBALS['options'][$name]['value'] ?? false;
}

function update_option(string $name, mixed $value, ?bool $autoload = null): bool
{
    $GLOBALS['options'][$name] = ['value' => $value, 'autoload' => $autoload];
    return true;
}

function current_time(string $type, bool $gmt = false): string
{
    return $gmt && $type === 'mysql' ? '2026-01-02 12:00:00' : 'not a GMT date';
}

function post(?string $status, string $type = 'post'): ?WP_Post
{
    return $status ? new WP_Post((object) ['ID' => 1, 'post_status' => $status, 'post_type' => $type, 'filter' => 'raw']) : null;
}

function check(string $name, mixed $expected, mixed $actual): void
{
    if ($actual !== $expected) {
        fprintf(STDERR, "%s: expected %s, got %s\n", $name, json_encode($expected), json_encode($actual));
        exit(1);
    }
}

require __DIR__ . '/../lib/feed_last_modified.php';

$save = fn (?string $before, string $after, string $type = 'post') => wp_after_insert_post(post($after, $type), $before !== null, post($before, $type));
$delete = fn (string $status) => do_action('after_delete_post', 1, post($status));
$last_modified = fn (string $timezone = 'GMT', string $post_type = 'any', string|false $date = false) => apply_filters('pre_get_lastpostmodified', $date, $timezone, $post_type);

check('no change yet, so core looks the date up', false, $last_modified());

foreach (
    [
        'published' => [true, fn () => $save(null, 'publish')],
        'edited' => [true, fn () => $save('publish', 'publish')],
        'scheduled post went live' => [true, fn () => $save('future', 'publish')],
        'trashed' => [true, fn () => $save('publish', 'trash')],
        'deleted without the trash' => [true, fn () => $delete('publish')],
        'draft saved' => [false, fn () => $save('draft', 'draft')],
        'deleted from the trash' => [false, fn () => $delete('trash')],
        'oEmbed cache saved' => [false, fn () => $save(null, 'publish', 'oembed_cache')],
    ] as $name => [$changes, $change]
) {
    // Autoloaded: a request has to read the date before it reads the posts.
    $old = ['value' => '2026-01-01 12:00:00', 'autoload' => true];
    $options = ['zw_last_post_modified' => $old];
    $change();
    check($name, $changes ? ['value' => '2026-01-02 12:00:00', 'autoload' => true] : $old, $options['zw_last_post_modified']);
}

check('feed', '2026-01-01 12:00:00', $last_modified());
check('other timezone', false, $last_modified('blog'));
check('one post type', false, $last_modified('GMT', 'post'));
check('date from another plugin', '2025-01-01 12:00:00', $last_modified('GMT', 'any', '2025-01-01 12:00:00'));

echo 'OK: every change a feed can show moves the date in its headers, and nothing else does' . PHP_EOL;
