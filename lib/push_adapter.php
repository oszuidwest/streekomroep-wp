<?php

// zw-webapp owns the push switch; the theme only names the push.
add_filter('zw_webapp_title', 'zw_webapp_push_title', 10, 2);

function zw_webapp_push_title($title, $post_id)
{
    if (has_term('breaking', 'ranking', $post_id)) {
        return 'Breaking';
    }
    if (has_term('leestip', 'ranking', $post_id)) {
        return 'Leestip';
    }

    // External callers may pass a page or CPT without region().
    $post = Timber::get_post($post_id);
    $region = $post instanceof \Streekomroep\Post ? $post->region() : null;

    return $region ? $region->name : $title;
}
