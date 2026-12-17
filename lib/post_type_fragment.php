<?php
$labels = [
    'name'                  => 'Fragmenten',
    'singular_name'         => 'Fragment',
    'menu_name'             => 'Fragmenten',
    'name_admin_bar'        => 'Fragment',
    'all_items'             => 'Alle fragmenten',
    'add_new_item'          => 'Nieuw fragment',
    'add_new'               => 'Voeg fragment toe',
    'new_item'              => 'Nieuw fragment',
    'edit_item'             => 'Bewerk fragment',
    'update_item'           => 'Update fragment',
    'view_item'             => 'Bekijk fragment',
    'view_items'            => 'Bekijk fragmenten',
    'search_items'          => 'Zoek fragment',
];
$args = [
    'label'                 => 'Fragment',
    'description'           => 'Nieuwsfragmenten',
    'labels'                => $labels,
    'supports'              => [ 'title', 'author', 'editor', 'thumbnail', 'comments', 'revisions', 'custom-fields', 'excerpt' ],
    'taxonomies'            => [ 'category', 'post_tag', 'regio', 'dossier' ],
    'hierarchical'          => false,
    'public'                => true,
    'show_ui'               => true,
    'show_in_menu'          => true,
    'menu_position'         => 5,
    'menu_icon'             => 'dashicons-embed-video',
    'show_in_admin_bar'     => true,
    'show_in_nav_menus'     => true,
    'can_export'            => true,
    'has_archive'           => true,
    'exclude_from_search'   => false,
    'publicly_queryable'    => true,
    'capability_type'       => 'post',
    'show_in_rest'          => true,
    'rest_base'             => 'fragmenten',
    'rewrite'               => ['slug' => 'video'],
];
register_post_type('fragment', $args);

// Edited in the Bunny Media panel of the block editor (lib/fragment_editor.php).
// Duration stays out of REST, so an open editor cannot overwrite what the media job wrote.
register_post_meta('fragment', 'fragment_type', [
    'type' => 'string',
    'single' => true,
    'default' => \Streekomroep\Fragment::TYPE_VIDEO,
    'show_in_rest' => ['schema' => ['enum' => [\Streekomroep\Fragment::TYPE_VIDEO, \Streekomroep\Fragment::TYPE_AUDIO]]],
    'revisions_enabled' => true,
]);
register_post_meta('fragment', 'fragment_url', [
    'type' => 'string',
    'single' => true,
    'show_in_rest' => ['schema' => ['format' => 'uri']],
    'sanitize_callback' => 'zw_normalize_bunny_url',
    'revisions_enabled' => true,
]);
