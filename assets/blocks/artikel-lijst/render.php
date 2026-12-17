<?php

zw_render_desking_block('blok_artikel_lijst', [
    'heading' => $attributes['heading'],
    'posts' => Timber\Timber::get_posts([
        'post_type' => 'post',
        'post_status' => 'publish',
        'posts_per_page' => max(1, min(24, (int) $attributes['count'])),
        'offset' => max(0, (int) $attributes['offset']),
        'no_found_rows' => true,
        'ignore_sticky_posts' => true,
        'tax_query' => [
            [
                'taxonomy' => 'ranking',
                'field' => 'slug',
                'terms' => ['top-story', 'achterkant'],
                'operator' => 'NOT IN',
            ],
        ],
    ]),
]);
