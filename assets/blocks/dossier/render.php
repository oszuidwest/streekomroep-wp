<?php

$dossier = get_term((int) $attributes['dossier'], 'dossier');
if (!$dossier instanceof WP_Term) {
    zw_render_desking_block('error', ['error' => 'Er is geen dossier geselecteerd']);
    return;
}

$heading = trim($attributes['heading']);

zw_render_desking_block('blok_dossier', [
    'heading' => $heading !== '' ? $heading : $dossier->name,
    'term' => Timber\Timber::get_term($dossier),
    'posts' => Timber\Timber::get_posts([
        'posts_per_page' => max(1, min(24, (int) $attributes['count'])),
        'offset' => max(0, (int) $attributes['offset']),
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
