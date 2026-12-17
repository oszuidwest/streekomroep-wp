<?php

$terms = Timber\Timber::get_terms([
    'taxonomy' => 'dossier',
    'hide_empty' => true,
]);

$minCount = 2;
$terms = array_filter($terms, fn ($term) => $term->count >= $minCount);

// Order dossiers without loading their individual posts.
global $wpdb;
$rows = $wpdb->get_results(
    'SELECT tt.term_id, MAX(p.post_date) AS latest'
    . ' FROM ' . $wpdb->term_relationships . ' tr'
    . ' INNER JOIN ' . $wpdb->term_taxonomy . ' tt ON tt.term_taxonomy_id = tr.term_taxonomy_id'
    . ' INNER JOIN ' . $wpdb->posts . ' p ON p.ID = tr.object_id'
    . " WHERE tt.taxonomy = 'dossier'"
    . " AND p.post_type = 'post'"
    . " AND p.post_status = 'publish'"
    . ' GROUP BY tt.term_id'
);

$latestByTerm = [];
foreach ($rows as $row) {
    $latestByTerm[(int) $row->term_id] = $row->latest;
}

// Include child-term publications when ordering parent dossiers.
$parents = get_terms([
    'taxonomy' => 'dossier',
    'hide_empty' => false,
    'fields' => 'id=>parent',
]);
$parents = is_wp_error($parents) ? [] : $parents;

foreach (array_keys($latestByTerm) as $termId) {
    $latest = $latestByTerm[$termId];
    $parent = (int) ($parents[$termId] ?? 0);
    $depth = 0;
    // Cap traversal to protect against corrupt parent cycles.
    while ($parent && $depth++ < 10) {
        if (strcmp($latest, $latestByTerm[$parent] ?? '') > 0) {
            $latestByTerm[$parent] = $latest;
        }
        $parent = (int) ($parents[$parent] ?? 0);
    }
}

usort($terms, fn ($lhs, $rhs) => strcmp($latestByTerm[$rhs->id] ?? '', $latestByTerm[$lhs->id] ?? ''));

zw_render_desking_block('blok_dossiers_carrousel', ['terms' => $terms]);
