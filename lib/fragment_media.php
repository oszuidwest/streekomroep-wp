<?php

/**
 * Syncs a fragment's feed enclosure, and for Bunny videos its duration and featured image.
 */

use Streekomroep\Fragment;
use Timber\Timber;

function zw_fragment_sync_media(int $post_id): void
{
    $fragment = Timber::get_post($post_id);
    if (!$fragment instanceof Fragment) {
        return;
    }

    $source_url = $fragment->getUrl();
    try {
        $video = $fragment->getVideo();
        // Feed readers cannot play HLS.
        $source = array_find($fragment->getSources(), fn ($source) => $source['type'] !== 'application/x-mpegURL');
    } catch (Throwable $error) {
        error_log('Failed to resolve media for fragment ' . $fragment->ID . ': ' . $error->getMessage());
        $video = null;
        $source = null;
    }

    $enclosure = null;
    if ($source) {
        $response = wp_safe_remote_head($source['src'], ['timeout' => 10, 'redirection' => 5]);
        $length = (int) wp_remote_retrieve_header($response, 'content-length');
        if (wp_remote_retrieve_response_code($response) === 200 && $length > 0) {
            $enclosure = implode("\n", [$source['src'], $length, $source['type']]);
        }
    }

    // Skip if the URL changed meanwhile.
    wp_cache_delete($fragment->ID, 'post_meta');
    if ($source_url !== get_post_meta($fragment->ID, 'fragment_url', true)) {
        return;
    }

    // Purge when the duration or enclosure changes, e.g. once a video plays.
    // A string, so update_post_meta() returns false when unchanged.
    $changed = $video && update_post_meta($fragment->ID, 'fragment_duur', (string) $video->getDuration());
    if ($video) {
        zw_fragment_sideload_thumbnail($fragment->ID, $video->getThumbnail());
    }

    // Enclosure last: the retry skips fragments that have one.
    $changed = ($enclosure ? update_post_meta($fragment->ID, 'enclosure', $enclosure) : delete_post_meta($fragment->ID, 'enclosure')) || $changed;

    // ZW Cacheman is optional.
    if ($changed && has_action('zw_cacheman_purge_post')) {
        // Linked articles embed the player too.
        foreach ([$fragment->ID, ...array_column(fragment_get_posts($fragment->ID)->to_array(), 'id')] as $id) {
            do_action('zw_cacheman_purge_post', $id);
        }
    }
}

/** Sets Bunny's thumbnail as featured image if there is none. */
function zw_fragment_sideload_thumbnail(int $post_id, ?string $poster): void
{
    if (!$poster || get_post_thumbnail_id($post_id)) {
        return;
    }

    // Not loaded outside wp-admin.
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/media.php';
    require_once ABSPATH . 'wp-admin/includes/image.php';

    $thumbnail_id = media_sideload_image($poster, $post_id, null, 'id');
    if ($thumbnail_id instanceof WP_Error) {
        error_log('Error uploading file: ' . $thumbnail_id->get_error_message());
        return;
    }

    set_post_thumbnail($post_id, $thumbnail_id);
}

add_action('zw_fragment_sync_media', 'zw_fragment_sync_media');

// Runs after REST has saved the panel meta.
add_action('wp_after_insert_post', function (int $post_id, WP_Post $post) {
    if ($post->post_type === 'fragment') {
        wp_schedule_single_event(time(), 'zw_fragment_sync_media', [$post_id]);
    }
}, 10, 2);

// Retry fragments without an enclosure.
add_action('zw_10mins', function () {
    $batch_size = (int) get_option('posts_per_rss');
    $page = (int) get_option('zw_fragment_enclosure_page', 1);
    $fragments = Timber::get_posts([
        'post_type' => 'fragment',
        'posts_per_page' => $batch_size,
        'paged' => $page,
        'no_found_rows' => true,
        'meta_key' => 'enclosure',
        'meta_compare' => 'NOT EXISTS',
    ]);

    update_option('zw_fragment_enclosure_page', count($fragments) < $batch_size ? 1 : $page + 1, false);
    foreach ($fragments as $fragment) {
        zw_fragment_sync_media($fragment->ID);
    }
});
