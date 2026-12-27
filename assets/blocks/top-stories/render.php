<?php

// The template renders a fixed three-slot grid; keep in sync with blok_top_stories.twig.
zw_render_desking_block('blok_top_stories', [
    'posts' => Timber\Timber::get_posts([
        'post_type' => 'post',
        'post_status' => 'publish',
        'posts_per_page' => 3,
        'no_found_rows' => true,
        'ignore_sticky_posts' => true,
        'tax_query' => [
            [
                'taxonomy' => 'ranking',
                'field' => 'slug',
                'terms' => 'top-story',
            ],
        ],
    ]),
]);
