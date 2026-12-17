<?php

/**
 * Copies a fragment's Bunny media data to WordPress: the duration, a featured image
 * when there is none, and the media file as core `enclosure` meta, which WordPress
 * prints in RSS and Atom feeds. Resolving costs a Bunny API call and a HEAD request,
 * so it runs off the editor request, and a video still encoding is tried again later.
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
        $sources = $fragment->getType() === Fragment::TYPE_AUDIO ? $fragment->getSources() : ($video?->getSources() ?? []);
    } catch (Throwable $error) {
        error_log('Failed to resolve media for fragment ' . $fragment->ID . ': ' . $error->getMessage());
        $video = null;
        $sources = [];
    }

    // Feed readers cannot play HLS, so only a direct media file qualifies.
    $source = array_find($sources, fn ($source) => $source['type'] !== 'application/x-mpegURL');
    $enclosure = null;
    if ($source) {
        $response = wp_safe_remote_head($source['src'], ['timeout' => 10, 'redirection' => 5]);
        $length = (int) wp_remote_retrieve_header($response, 'content-length');
        if (wp_remote_retrieve_response_code($response) === 200 && $length > 0) {
            $enclosure = implode("\n", [$source['src'], $length, $source['type']]);
        }
    }

    // Never write a result for a URL an editor replaced while we were resolving.
    wp_cache_delete($fragment->ID, 'post_meta');
    if ($source_url !== get_post_meta($fragment->ID, 'fragment_url', true)) {
        return;
    }

    $enclosure ? update_post_meta($fragment->ID, 'enclosure', $enclosure) : delete_post_meta($fragment->ID, 'enclosure');
    if ($video) {
        // A new duration means a video that just became playable, and pages cached while
        // Bunny encoded show no player yet. A string, so an unchanged value returns false.
        $new = update_post_meta($fragment->ID, 'fragment_duur', (string) $video->getDuration());
        zw_fragment_sideload_thumbnail($fragment->ID, $video->getThumbnail());
        if ($new) {
            do_action('zw_cacheman_purge_post', $fragment->ID);
        }
    }
}

/** Makes Bunny's thumbnail the featured image of a fragment that has none. */
function zw_fragment_sideload_thumbnail(int $post_id, ?string $poster): void
{
    if (!$poster || get_post_thumbnail_id($post_id)) {
        return;
    }

    // Cron runs outside wp-admin, where these are not loaded.
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/media.php';
    require_once ABSPATH . 'wp-admin/includes/image.php';

    $tempPath = download_url($poster);
    if ($tempPath instanceof WP_Error) {
        error_log('Error downloading file: ' . $tempPath->get_error_message());
        return;
    }

    $parent = get_post($post_id);
    $thumbnail_id = media_handle_sideload(['name' => basename($poster), 'tmp_name' => $tempPath], $post_id, null, [
        'post_date' => $parent->post_date,
        'post_date_gmt' => $parent->post_date_gmt,
        'meta_input' => ['bunny_poster_url' => $poster],
    ]);
    if ($thumbnail_id instanceof WP_Error) {
        error_log('Error uploading file: ' . $thumbnail_id->get_error_message());
        return;
    }

    set_post_thumbnail($post_id, $thumbnail_id);
}

add_action('zw_fragment_sync_media', 'zw_fragment_sync_media');

// Runs after REST has saved the meta of the Bunny Media panel.
add_action('wp_after_insert_post', function (int $post_id, WP_Post $post) {
    if ($post->post_type === 'fragment') {
        wp_schedule_single_event(time(), 'zw_fragment_sync_media', [$post_id]);
    }
}, 10, 2);

// Retry fragments without an enclosure, e.g. videos that were still encoding.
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
