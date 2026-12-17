<?php

/*
 * Desking: the front page is the static front page's content, built from the
 * theme's own blocks. Only administrators may edit it, as with the old Desking
 * options page.
 */

// One folder per block in assets/blocks, with its block.json and render.php.
add_action('init', function (): void {
    foreach (glob(get_theme_file_path('assets/blocks/*/block.json')) as $file) {
        register_block_type($file);
    }
});

/** @return string[] */
function zw_desking_blocks(): array
{
    return array_values(array_filter(
        array_keys(WP_Block_Type_Registry::get_instance()->get_all_registered()),
        fn (string $name) => str_starts_with($name, 'streekomroep/')
    ));
}

/** Primes attachment caches for one Desking block to avoid per-image database queries. */
function zw_prime_front_page_caches(array $block): void
{
    $attachments = [];

    foreach ($block['posts'] ?? [] as $post) {
        $attachments[] = get_post_thumbnail_id($post->ID);
    }

    foreach (array_merge($block['videos'] ?? [], $block['shows'] ?? []) as $item) {
        $attachments[] = get_post_thumbnail_id($item['show']->ID);
    }

    // Use raw term meta to avoid eager ACF image hydration.
    foreach ($block['terms'] ?? [] as $term) {
        $attachments[] = get_term_meta($term->id, 'dossier_afbeelding_hoog', true);
    }

    if (!empty($block['term'])) {
        $attachments[] = get_term_meta($block['term']->id, 'dossier_afbeelding_breed', true);
        $attachments[] = get_term_meta($block['term']->id, 'dossier_afbeelding_hoog', true);
    }

    $attachments = array_filter(wp_parse_id_list($attachments));
    if ($attachments) {
        _prime_post_caches($attachments, false, true);

        // ACF image formatting resolves attachment parent permalinks.
        $parents = array_unique(array_filter(array_map(wp_get_post_parent_id(...), $attachments)));
        if ($parents) {
            _prime_post_caches($parents, true, true);
        }
    }
}

/** Renders a Desking block's template; called from the blocks' render.php. */
function zw_render_desking_block(string $template, array $block): void
{
    zw_prime_front_page_caches($block);
    Timber\Timber::render('blocks/' . $template . '.twig', array_merge(Timber\Timber::context_global(), ['block' => $block]));
}

function zw_is_front_page_id(int $post_id): bool
{
    return get_option('show_on_front') === 'page' && $post_id && $post_id === (int) get_option('page_on_front');
}

// The front page always opens in the block editor, even while it is still empty.
add_filter('use_block_editor_for_post', function (bool $use, $post): bool {
    return $post instanceof WP_Post && zw_is_front_page_id($post->ID) ? true : $use;
}, 1001, 2);

// The front page takes only Desking blocks. Other editors never load them: see the editor assets below.
add_filter('allowed_block_types_all', function ($allowed, WP_Block_Editor_Context $context) {
    return $context->post && zw_is_front_page_id($context->post->ID) ? zw_desking_blocks() : $allowed;
}, 20, 2);

// Desking stays administrator work: editing the front page needs manage_options.
add_filter('map_meta_cap', function (array $caps, string $cap, int $user_id, array $args): array {
    if (in_array($cap, ['edit_post', 'edit_page', 'delete_post', 'delete_page', 'publish_post'], true) && zw_is_front_page_id((int) ($args[0] ?? 0))) {
        $caps[] = 'manage_options';
    }

    return $caps;
}, 10, 4);

add_action('admin_menu', function (): void {
    $front_page = (int) get_option('page_on_front');
    if (!zw_is_front_page_id($front_page)) {
        return;
    }

    add_menu_page('Desking', 'Desking', 'manage_options', 'post.php?post=' . $front_page . '&action=edit', '', 'dashicons-layout');
});

// The editor script and the sketch styles load only in the front page editor, so no other editor offers the blocks.
add_action('enqueue_block_editor_assets', function (): void {
    if (!zw_is_front_page_id((int) get_post()?->ID)) {
        return;
    }

    $version = wp_get_theme()->get('Version');
    wp_enqueue_script('streekomroep-desking', get_theme_file_uri('dist/blocks/editor.js'), ['wp-block-editor', 'wp-blocks', 'wp-components', 'wp-core-data', 'wp-element'], $version, true);
    wp_add_inline_script('streekomroep-desking', 'var zwDeskingBlocks = ' . wp_json_encode(zw_desking_blocks()) . ';', 'before');
});

// enqueue_block_assets also fills the editor canvas iframe.
add_action('enqueue_block_assets', function (): void {
    if (is_admin() && zw_is_front_page_id((int) get_post()?->ID)) {
        wp_enqueue_style('streekomroep-desking', get_theme_file_uri('assets/blocks/sketch.css'), [], wp_get_theme()->get('Version'));
    }
});
