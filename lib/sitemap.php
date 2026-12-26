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
 * @return string The query. Yoast's query for the next posts gets their IDs instead of the sort.
 */
function zw_batch_sitemap_query($sql)
{
    global $wpdb;
    static $ids = [];
    static $next = '';

    // Only Yoast's whole query matches: its columns, the sort in one pair of brackets, and its join.
    if (
        !preg_match('/^(\s*SELECT l\.ID,[^()]+FROM )\(((?:[^()]++|\((?2)\))*+)\)(\s*o JOIN \S+ l ON l\.ID = o\.ID\s*)$/', $sql, $query)
        || !preg_match('/^(\s*SELECT (\S+)\.ID\s+FROM \2\s.+ORDER BY \2\.post_modified ASC) LIMIT (\d+) OFFSET (\d+)\s*$/s', $query[2], $sort)
    ) {
        return $sql;
    }

    // The sort runs as it is, with the filters of other plugins.
    [, $sorted, $table, $count, $offset] = $sort;
    if (!$ids || $next !== $sorted . $offset) {
        // Ten steps of 100 are a whole sitemap.
        $ids = $wpdb->get_col($sorted . ' LIMIT ' . 10 * $count . ' OFFSET ' . $offset); // phpcs:ignore WordPress.DB.PreparedSQL -- Yoast has prepared it.
    }
    $next = $sorted . ($offset + $count);
    $post_ids = array_map(intval(...), array_splice($ids, 0, $count));

    _prime_post_caches($post_ids, false);
    // Yoast reads only the meta of a featured image, but also the status of an image in the text.
    update_postmeta_cache(array_filter(array_map(get_post_thumbnail_id(...), $post_ids)));
    preg_match_all('/wp-image-(\d+)/', implode(' ', array_column(array_map(get_post(...), $post_ids), 'post_content')), $images);
    _prime_post_caches(array_filter(wp_parse_id_list($images[1])), false);

    // A join of another plugin can return a post twice, which a list of IDs can't.
    if (!$post_ids || $post_ids !== array_unique($post_ids)) {
        return $sql;
    }

    $list = implode(',', $post_ids);

    $next_posts = 'SELECT ID FROM ' . $table . ' WHERE ID IN (' . $list . ') ORDER BY FIELD(ID,' . $list . ') LIMIT ' . $count;

    return $query[1] . '(' . $next_posts . ')' . $query[3];
}
