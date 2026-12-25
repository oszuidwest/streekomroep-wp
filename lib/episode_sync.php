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
    $credentials = BunnyClient::getCredentials('tv');
    if (!$credentials) {
        return;
    }

    // One list of the whole library takes far fewer requests than one per show.
    $episodes = [];
    try {
        foreach ((new BunnyClient($credentials))->fetchLibrary() as $video) {
            if (!empty($video->collectionId)) {
                $episodes[$video->collectionId][] = VideoCollection::prepareForStorage($video);
            }
        }
    } catch (Exception $e) {
        // Every show keeps its episodes, and the next run tries again.
        error_log($e);
        return;
    }

    // An empty library, or one without collections, is a fault at Bunny and must not empty the shows.
    if (!$episodes) {
        return;
    }

    $shows = Timber::get_posts([
        'post_type' => 'tv',
        'ignore_sticky_posts' => true,
        'nopaging' => true,
    ]);
    foreach ($shows as $show) {
        // Editors paste the ID from the address bar of Bunny, often with "&orderBy=date#noscroll" behind it.
        $collectionId = preg_replace('/[^0-9a-f-].*/', '', (string) $show->meta('tv_show_gemist_locatie'));
        $videos = $episodes[$collectionId] ?? [];
        // update_post_meta() compares objects by identity, so it would also write every unchanged list.
        if (serialize($videos) === (get_post_meta($show->ID)[ZW_TV_META_VIDEOS][0] ?? null)) {
            continue;
        }

        // Only a change resets the catch-up data and purges the show page, front page and TV archive. ZW Cacheman is optional.
        // WordPress strips backslashes, so a title with one is written in every run and gives false here.
        if (update_post_meta($show->ID, ZW_TV_META_VIDEOS, $videos) !== false) {
            TvGemistCache::invalidate();
            do_action('zw_cacheman_purge_post', $show->ID);
        }
    }
}
