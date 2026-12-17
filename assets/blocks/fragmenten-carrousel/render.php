<?php

zw_render_desking_block('blok_fragmenten_carrousel', [
    'heading' => $attributes['heading'],
    'posts' => Timber\Timber::get_posts([
        'post_type' => 'fragment',
        'post_status' => 'publish',
        'posts_per_page' => 5,
        'no_found_rows' => true,
        'ignore_sticky_posts' => true,
    ]),
]);
