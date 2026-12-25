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

    $source_url = $fragment->raw_meta('fragment_url');
    try {
        // Fresh: the copy can be a day old, and an outage must not look like a deleted video.
        $video = $fragment->getVideo(fresh: true);
        $media_url = $video ? $video->getMP4Url() : $fragment->getAudioUrl();
    } catch (Throwable $error) {
        error_log('Failed to resolve media for fragment ' . $fragment->ID . ': ' . $error->getMessage());
        // An enclosure of this video still holds until Bunny answers. The batch below skips it, so it needs its own retry.
        // Without one, or with one of a replaced video, the batch adds it.
        if (str_contains((string) $fragment->raw_meta('enclosure'), basename(trim($source_url)))) {
            wp_schedule_single_event(time() + 10 * MINUTE_IN_SECONDS, 'zw_fragment_sync_media', [$post_id]);
            return;
        }

        $video = null;
        $media_url = null;
    }

    $enclosure = null;
    if ($media_url) {
        $response = wp_safe_remote_head($media_url, ['timeout' => 10, 'redirection' => 5]);
        $length = (int) wp_remote_retrieve_header($response, 'content-length');
        if (wp_remote_retrieve_response_code($response) === 200 && $length > 0) {
            $enclosure = implode("\n", [$media_url, $length, $video ? 'video/mp4' : 'audio/mpeg']);
        }
    }

    $thumbnail_id = 0;
    if ($video?->getThumbnail() && !get_post_thumbnail_id($fragment->ID)) {
        // Not loaded outside wp-admin.
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        $thumbnail_id = media_sideload_image($video->getThumbnail(), $fragment->ID, null, 'id');
        if (is_wp_error($thumbnail_id)) {
            error_log('Error uploading file: ' . $thumbnail_id->get_error_message());
            $thumbnail_id = 0;
        }
    }

    // Write nothing if an editor changed the URL during the slow calls above.
    wp_cache_delete($fragment->ID, 'post_meta');
    if ($source_url !== get_post_meta($fragment->ID, 'fragment_url', true)) {
        return;
    }

    // Pages cached while Bunny encoded have no player yet, so purge when the duration or enclosure changes.
    // A string, so update_post_meta() returns false when unchanged.
    $changed = $video && update_post_meta($fragment->ID, 'fragment_duur', (string) $video->getDuration());
    if ($thumbnail_id) {
        set_post_thumbnail($fragment->ID, $thumbnail_id);
    }

    // Enclosure last: the retry skips fragments that have one.
    $changed = ($enclosure ? update_post_meta($fragment->ID, 'enclosure', $enclosure) : delete_post_meta($fragment->ID, 'enclosure')) || $changed;

    // ZW Cacheman is optional; without it, skip the article lookup.
    if ($changed && has_action('zw_cacheman_purge_post')) {
        // Linked articles embed the player too.
        foreach ([$fragment->ID, ...array_column(fragment_get_posts($fragment->ID)->to_array(), 'id')] as $id) {
            do_action('zw_cacheman_purge_post', $id);
        }
    }
}

add_action('zw_fragment_sync_media', 'zw_fragment_sync_media');

// Queued after REST has saved the panel meta, so the Bunny calls run in cron.
add_action('wp_after_insert_post', function (int $post_id, WP_Post $post) {
    if ($post->post_type === 'fragment') {
        wp_schedule_single_event(time(), 'zw_fragment_sync_media', [$post_id]);
    }
}, 10, 2);

// Retry fragments without an enclosure, e.g. videos Bunny was still encoding.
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
