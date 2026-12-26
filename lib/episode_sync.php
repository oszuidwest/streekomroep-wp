<?php

/**
 * Syncs the episodes of all TV shows from Bunny every ten minutes.
 */

use Streekomroep\BunnyClient;
use Streekomroep\TvGemistCache;
use Streekomroep\VideoCollection;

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
    } catch (Exception | TypeError $e) {
        // Every show keeps its episodes, and the next run tries again. A page size like "abc" gives a TypeError.
        error_log($e);
        return;
    }

    if (!$episodes) {
        error_log('Bunny returned no TV videos with a collection. All shows keep their episodes.');
        return;
    }

    foreach (get_posts(['post_type' => 'tv', 'numberposts' => -1]) as $show) {
        // Without a key WordPress returns the rows as stored.
        $meta = get_post_meta($show->ID);
        // Editors paste the ID from the address bar of Bunny, often with "&orderBy=date#noscroll" behind it.
        $collectionId = preg_replace('/[^0-9a-f-].*/', '', $meta['tv_show_gemist_locatie'][0] ?? '');
        $videos = $episodes[$collectionId] ?? [];
        // update_post_meta() compares objects by identity, so it would also write every unchanged list.
        if (serialize($videos) === ($meta[ZW_TV_META_VIDEOS][0] ?? null)) {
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
