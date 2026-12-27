<?php

$dossier = get_term($attributes['dossier'], 'dossier');
if (!$dossier instanceof WP_Term) {
    zw_render_desking_block('error', ['error' => 'Er is geen dossier geselecteerd']);
    return;
}

$heading = trim($attributes['heading']);

zw_render_desking_block('blok_dossier', [
    'heading' => $heading !== '' ? $heading : zw_plain_text($dossier->name),
    'term' => Timber\Timber::get_term($dossier),
    'posts' => Timber\Timber::get_posts([
        'posts_per_page' => $attributes['count'],
        'offset' => $attributes['offset'],
        'post_type' => 'post',
        'post_status' => 'publish',
        'no_found_rows' => true,
        'ignore_sticky_posts' => true,
        'tax_query' => [
            [
                'taxonomy' => 'dossier',
                'terms' => $dossier->term_id,
            ],
        ],
    ]),
]);
