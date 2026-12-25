<?php

/**
 * Remembers the newest modified date of all published posts, which core looks up for the Last-Modified and ETag
 * headers of every feed. wp_posts has no index on the GMT dates, so without a persistent object cache each feed
 * request reads all published posts, twice.
 */

function zw_last_post_modified(string|false $date, string $timezone, string $post_type): string|false
{
    // Feeds only ask for this combination. A persistent object cache already keeps core's own copy.
    if ($date !== false || [$timezone, $post_type] !== ['GMT', 'any'] || wp_using_ext_object_cache()) {
        return $date;
    }

    // Read the version before the posts. When a post changes in between, the date is stored under the old version and
    // never used, so a new article can't stay hidden behind a 304.
    $version = get_option('zw_last_post_modified_version');
    $stored = get_transient('zw_last_post_modified');
    if (is_array($stored) && $stored['version'] === $version) {
        return $stored['date'];
    }

    remove_filter('pre_get_lastpostmodified', 'zw_last_post_modified');
    $date = get_lastpostmodified($timezone, $post_type);
    add_filter('pre_get_lastpostmodified', 'zw_last_post_modified', 10, 3);

    // The version handles every change WordPress reports. The short lifetime is for the rest, such as a database import.
    set_transient('zw_last_post_modified', ['version' => $version, 'date' => $date], 10 * MINUTE_IN_SECONDS);

    return $date;
}

add_filter('pre_get_lastpostmodified', 'zw_last_post_modified', 10, 3);

function zw_expire_last_post_modified(string $new_status, string $old_status): void
{
    if (in_array('publish', [$new_status, $old_status], true) && !wp_using_ext_object_cache()) {
        update_option('zw_last_post_modified_version', uniqid('', true), true);
    }
}

add_action('transition_post_status', 'zw_expire_last_post_modified', 10, 2);
// Deleting a post without the trash changes no status.
add_action('after_delete_post', fn (int $post_id, WP_Post $post) => zw_expire_last_post_modified($post->post_status, $post->post_status), 10, 2);
