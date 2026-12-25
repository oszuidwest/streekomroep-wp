<?php

/**
 * Tests which changes to posts move the stored date, and that only post feeds use it.
 *
 * Run with: composer test:feed-last-modified
 */

define('ABSPATH', __DIR__ . '/../vendor/roots/wordpress-no-content/');
define('WPINC', 'wp-includes');
foreach (['plugin', 'class-wpdb', 'post', 'class-wp-post', 'query', 'class-wp-query'] as $file) {
    require_once ABSPATH . WPINC . '/' . $file . '.php';
}

// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The main query, for is_feed() and is_comment_feed().
$wp_query = new WP_Query();
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WordPress core test double.
$wp_post_types = [
    'post' => (object) ['publicly_queryable' => true, '_builtin' => true, 'public' => true],
    'fragment' => (object) ['publicly_queryable' => true, '_builtin' => false, 'public' => true],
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

function delete_option(string $name): void
{
    unset($GLOBALS['options'][$name]);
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

// Autoloaded: a request has to read the date before it reads the posts.
$old = ['value' => '2026-01-01 12:00:00', 'autoload' => true];
$new = ['value' => '2026-01-02 12:00:00', 'autoload' => true];
$cases = [
    'published' => [$new, fn () => $save(null, 'publish')],
    'edited' => [$new, fn () => $save('publish', 'publish')],
    'scheduled post went live' => [$new, fn () => $save('future', 'publish')],
    'trashed' => [$new, fn () => $save('publish', 'trash')],
    'fragment made private' => [$new, fn () => $save('publish', 'private', 'fragment')],
    'deleted without the trash' => [$new, fn () => $delete('publish')],
    'draft saved' => [$old, fn () => $save('draft', 'draft')],
    'deleted from the trash' => [$old, fn () => $delete('trash')],
    'oEmbed cache saved' => [$old, fn () => $save(null, 'publish', 'oembed_cache')],
];
foreach ($cases as $name => [$expected, $change]) {
    $options = ['zw_last_post_modified' => $old];
    $change();
    check($name, $expected, $options['zw_last_post_modified']);
}

$wp_query->is_feed = true;
do_action('after_switch_theme');
check('no change yet or another theme since, so core looks the date up', false, $last_modified());
check('a read stores nothing', [], $options);
$save(null, 'publish');
check('first change', $new, $options['zw_last_post_modified'] ?? null);

$options = ['zw_last_post_modified' => $old];
check('post feed', $old['value'], get_lastpostmodified('GMT'));
$wp_query->is_comment_feed = true;
check('comment feed, where core compares the date with the comments', false, $last_modified());
$wp_query->is_comment_feed = false;
check('other timezone', false, $last_modified('blog'));
check('one post type', false, $last_modified('GMT', 'post'));
check('date from another plugin', '2025-01-01 12:00:00', $last_modified('GMT', 'any', '2025-01-01 12:00:00'));

$wp_query->is_feed = false;
check('outside feeds', false, $last_modified());

echo 'OK: changes to published posts move the stored date, and only post feeds use it' . PHP_EOL;
