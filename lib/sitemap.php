<?php

/**
 * Builds Yoast's sitemaps of articles, videos and shows with far fewer queries and the same output.
 *
 * Yoast sorts all posts again for every 100 it needs, and then looks up each post and image by itself.
 * This only looks at Yoast's SQL: if a later version changes that, sitemaps are slow again but not broken.
 */

// Yoast applies this filter right before it gets the posts of a sitemap.
add_filter('wpseo_posts_where', function ($where) {
    add_filter('query', 'zw_batch_sitemap_query');

    return $where;
});

/**
 * Sorts the posts of a sitemap once, and loads everything Yoast is going to look up for the next posts.
 *
 * @param string $sql Any query.
 * @return string The query, with IDs instead of the sort if it is Yoast's.
 */
function zw_batch_sitemap_query($sql)
{
    global $wpdb;
    static $ids = [];
    static $next = '';

    // Only the subquery that sorts the posts is replaced, so the rest of Yoast's query may change.
    if (!preg_match('/^\s*SELECT l\.ID,[^()]+\(\s*((SELECT (\S+)\.ID\s+FROM \3\s.+ORDER BY \3\.post_modified ASC) LIMIT (\d+) OFFSET (\d+))\s*\)\s*o JOIN /s', $sql, $query)) {
        return $sql;
    }

    // The sort runs as it is, with the filters of other plugins.
    [, $subquery, $sorted, $table, $count, $offset] = $query;
    if (!$ids || $next !== $sorted . $offset) {
        // Ten steps of 100 are a whole sitemap.
        $ids = $wpdb->get_col($sorted . ' LIMIT ' . 10 * $count . ' OFFSET ' . $offset); // phpcs:ignore WordPress.DB.PreparedSQL -- Yoast has prepared it.
    }
    $next = $sorted . ($offset + $count);
    $post_ids = array_map(intval(...), array_splice($ids, 0, $count));
    if (!$post_ids) {
        return $sql;
    }

    _prime_post_caches($post_ids, false);
    $posts = array_map(get_post(...), $post_ids);
    preg_match_all('/wp-image-(\d+)/', implode(' ', array_column($posts, 'post_content')), $images);
    $text_images = wp_parse_id_list($images[1]);
    // Yoast reads only the meta of a featured image, but also the status of an image in the text.
    _prime_post_caches($text_images, false, false);
    update_postmeta_cache([...array_map(get_post_thumbnail_id(...), $posts), ...$text_images]);

    // MariaDB ignores the order of a subquery without a LIMIT.
    $list = implode(',', $post_ids);

    return str_replace($subquery, 'SELECT ID FROM ' . $table . ' WHERE ID IN (' . $list . ') ORDER BY FIELD(ID,' . $list . ') LIMIT ' . $count, $sql);
}
