<?php

/**
 * Remembers when a published post last changed, for the Last-Modified and ETag headers of every feed. Core takes the
 * newest date in wp_posts, which has no index on the GMT dates, so each feed request reads all published posts, twice.
 * Core's date also stays the same when an older post is removed, or when a scheduled post goes live after another edit.
 */

add_filter('pre_get_lastpostmodified', function (string|false $date, string $timezone, string $post_type): string|false {
    // Feeds only ask for this combination. Without the option, before the first change, core looks the date up.
    return $date === false && [$timezone, $post_type] === ['GMT', 'any'] ? get_option('zw_last_post_modified') : $date;
}, 10, 3);

function zw_store_last_post_modified(WP_Post $post, ?WP_Post $post_before = null): void
{
    // Skip types no feed can show, such as the oEmbed cache.
    if (is_post_type_viewable($post->post_type) && in_array('publish', [$post->post_status, $post_before?->post_status], true)) {
        // Autoloaded, so a request reads the date before the posts and never sends a new date with old posts.
        update_option('zw_last_post_modified', current_time('mysql', true), true);
    }
}

// Runs after the terms and meta are saved, unlike transition_post_status.
add_action('wp_after_insert_post', fn (int $post_id, WP_Post $post, bool $update, ?WP_Post $post_before) => zw_store_last_post_modified($post, $post_before), 10, 4);
// Deleting a post without the trash saves nothing.
add_action('after_delete_post', fn (int $post_id, WP_Post $post) => zw_store_last_post_modified($post), 10, 2);
