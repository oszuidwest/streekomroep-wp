<?php

/**
 * Syncs the episodes of all TV shows from Bunny every ten minutes.
 */

use Streekomroep\BunnyClient;
use Streekomroep\TvGemistCache;
use Streekomroep\VideoCollection;
use Timber\Timber;

add_action('zw_10mins', 'zw_project_cron');
function zw_project_cron()
{
    $shows = Timber::get_posts([
        'post_type' => 'tv',
        'ignore_sticky_posts' => true,
        'nopaging' => true,
    ]);

    $credentials = BunnyClient::getCredentials('tv');
    if (!$credentials) {
        return;
    }

    $client = new BunnyClient($credentials);
    // Scheduled posts wait behind this event, so stop well before the cron lock expires after 60 seconds.
    $deadline = microtime(true) + 40;

    $episodes = [];
    foreach ($shows as $show) {
        if ($collectionId = $show->meta('tv_show_gemist_locatie')) {
            $episodes[$collectionId] = [];
        }
    }

    // One listing of the whole library takes far fewer requests than one per show.
    try {
        $library = $client->listVideos('', $deadline);
        foreach ($library as $video) {
            if (isset($episodes[$video->collectionId ?? ''])) {
                $episodes[$video->collectionId][$video->guid] = VideoCollection::prepareForStorage($video);
            }
        }

        // An empty library is a fault at Bunny, not a reason to empty every show.
        if (!$library->getReturn()) {
            throw new Exception('Bunny returned an empty library');
        }
    } catch (Exception $e) {
        error_log($e);
        return;
    }

    foreach ($shows as $show) {
        $collectionId = $show->meta('tv_show_gemist_locatie');
        $videos = $collectionId ? $episodes[$collectionId] : [];
        $stored = get_post_meta($show->ID, ZW_TV_META_VIDEOS, true);
        $stored = array_column(is_array($stored) ? $stored : [], null, 'guid');

        // The library list can be incomplete, so an episode only disappears when the show's own list confirms it.
        if ($collectionId && (!$videos || array_diff_key($stored, $videos))) {
            try {
                $videos = array_map(VideoCollection::prepareForStorage(...), $client->fetchCollection($collectionId, $deadline));
            } catch (Exception $e) {
                error_log($e);
                $videos = array_replace($stored, $videos);
            }
        }

        $videos = array_values($videos);
        // update_post_meta() compares objects by identity, so it would also write every unchanged list.
        if (serialize($videos) === (get_post_meta($show->ID)[ZW_TV_META_VIDEOS][0] ?? null)) {
            continue;
        }

        // Only a change resets the catch-up data and purges the show page, front page and TV archive. ZW Cacheman is optional.
        if (update_post_meta($show->ID, ZW_TV_META_VIDEOS, $videos) !== false) {
            TvGemistCache::invalidate();
            do_action('zw_cacheman_purge_post', $show->ID);
        }
    }
}
