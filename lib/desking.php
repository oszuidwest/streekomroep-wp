<?php

// Desking: the static front page is built from the theme's own blocks, and only administrators may edit it.

function zw_desking_block_settings(): array
{
    $heading = ['type' => 'string', 'default' => ''];
    $count = ['type' => 'integer', 'minimum' => 1, 'maximum' => 24];
    $offset = ['type' => 'integer', 'default' => 0, 'minimum' => 0, 'maximum' => 24];

    return [
        'streekomroep/artikel-lijst' => [
            'title' => 'Artikelen lijst',
            'description' => 'De nieuwste artikelen, zonder top stories en achterkant.',
            'attributes' => [
                'heading' => $heading,
                'count' => $count + ['default' => 6],
                'offset' => $offset,
            ],
        ],
        'streekomroep/dossier' => [
            'title' => 'Dossier',
            'description' => 'De nieuwste artikelen uit één dossier.',
            'attributes' => [
                'heading' => $heading,
                'dossier' => ['type' => 'integer', 'default' => 0],
                'count' => $count + ['default' => 4],
                'offset' => $offset,
            ],
        ],
        'streekomroep/dossiers-carrousel' => [
            'title' => 'Dossiers carrousel',
            'description' => 'Dossiers met minstens twee artikelen of fragmenten, die met het nieuwste artikel eerst.',
            'attributes' => [
                'heading' => $heading,
            ],
        ],
        'streekomroep/fragmenten-carrousel' => [
            'title' => 'Fragmenten carrousel',
            'description' => 'De vijf nieuwste fragmenten.',
            'attributes' => [
                'heading' => $heading,
            ],
        ],
        'streekomroep/nu-op-fmtv' => [
            'title' => 'Nu op FM/TV',
            'description' => 'Wat er nu op Zuidwest FM en vandaag op Zuidwest TV is.',
        ],
        'streekomroep/top-stories' => [
            'title' => 'Top stories',
            'description' => 'De drie artikelen met de ranking Top story.',
        ],
        'streekomroep/tv-gemist' => [
            'title' => 'TV gemist',
            'description' => 'De nieuwste uitzendingen van Zuidwest TV.',
            'attributes' => [
                'heading' => $heading,
                'count' => $count + ['default' => 4],
                'dedupe' => ['type' => 'boolean', 'default' => true],
            ],
        ],
    ];
}

// Each block renders with assets/blocks/<name>/render.php.
add_action('init', function (): void {
    foreach (zw_desking_block_settings() as $name => $settings) {
        $render = get_theme_file_path('assets/blocks/' . explode('/', $name)[1] . '/render.php');
        register_block_type($name, $settings + [
            'api_version' => 3,
            'category' => 'theme',
            'icon' => 'layout',
            'supports' => [
                'html' => false,
                'className' => false,
                'customClassName' => false,
                'reusable' => false,
            ],
            'render_callback' => static function (array $attributes) use ($render) {
                ob_start();
                require $render;
                return ob_get_clean();
            },
        ]);
    }
});

// The editor shows sketches and never reads content.rendered, so REST responses for editing leave the blocks out of it.
// Yoast does need the blocks: it renders the content on wp_insert_post to collect the links and images in it.
add_filter('rest_request_before_callbacks', function ($response, $handler, WP_REST_Request $request) {
    $skip = static function (?string $html, array $block) use ($request): ?string {
        $editing = $request['context'] === 'edit' && doing_filter('the_content') && !doing_action('wp_insert_post');

        return $editing && str_starts_with((string) $block['blockName'], 'streekomroep/') ? '' : $html;
    };

    add_filter('pre_render_block', $skip, 10, 2);
    add_filter('rest_request_after_callbacks', static function ($response) use ($skip) {
        remove_filter('pre_render_block', $skip);

        return $response;
    });

    return $response;
}, 10, 3);

/** Primes attachment caches for one Desking block to avoid per-image database queries. */
function zw_prime_front_page_caches(array $block): void
{
    $attachments = [];

    foreach ($block['posts'] ?? [] as $post) {
        $attachments[] = get_post_thumbnail_id($post->ID);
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
    return $use || ($post instanceof WP_Post && zw_is_front_page_id($post->ID));
}, 1001, 2);

// The front page takes only Desking blocks. Other editors never offer them: see the editor assets below.
add_filter('allowed_block_types_all', function ($allowed, WP_Block_Editor_Context $context) {
    return $context->post && zw_is_front_page_id($context->post->ID) ? array_keys(zw_desking_block_settings()) : $allowed;
}, 20, 2);

// Desking stays administrator work: editing the front page needs manage_options. WordPress already guards deleting it.
add_filter('map_meta_cap', function (array $caps, string $cap, int $user_id, array $args): array {
    if (in_array($cap, ['edit_post', 'edit_page', 'publish_post'], true) && zw_is_front_page_id((int) ($args[0] ?? 0))) {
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

// Only the front page editor loads the script that registers the Desking blocks, so no other editor offers them.
add_action('enqueue_block_editor_assets', function (): void {
    if (!zw_is_front_page_id((int) get_post()?->ID)) {
        return;
    }

    $version = wp_get_theme()->get('Version');
    wp_enqueue_script('streekomroep-desking', get_theme_file_uri('dist/blocks/editor.js'), ['wp-block-editor', 'wp-blocks', 'wp-components', 'wp-core-data', 'wp-element', 'wp-html-entities'], $version, true);
});

// The sketches use the theme's Tailwind classes, in the canvas iframe only: WordPress collects its assets with this check off.
add_action('enqueue_block_assets', function (): void {
    if (is_admin() && !wp_should_load_block_editor_scripts_and_styles() && zw_is_front_page_id((int) get_post()?->ID)) {
        wp_enqueue_style('streekomroep-desking', get_theme_file_uri('dist/editor.css'), [], wp_get_theme()->get('Version'));
    }
});
