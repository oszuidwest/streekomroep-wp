<?php

/**
 * Bunny Media panel of the fragment editor.
 *
 * Videos go from the browser straight to Bunny with a signed ticket: past our upload limit, and without the API key.
 */

use Streekomroep\BunnyClient;
use Streekomroep\VideoRenderer;

// The Bunny Media panel needs the block editor.
add_filter('use_block_editor_for_post', fn (bool $use, WP_Post $post) => $use || $post->post_type === 'fragment', 101, 2);

add_action('enqueue_block_editor_assets', function () {
    if (get_current_screen()?->post_type === 'fragment') {
        wp_enqueue_script(
            'zw-fragment-panel',
            get_theme_file_uri('dist/fragment-panel.js'),
            ['wp-api-fetch', 'wp-components', 'wp-core-data', 'wp-data', 'wp-editor', 'wp-element', 'wp-plugins'],
            wp_get_theme()->get('Version'),
            true
        );
    }
});

add_action('rest_api_init', function () {
    $can_edit = fn (WP_REST_Request $request) => get_post_type((int) $request['id']) === 'fragment'
        && current_user_can('edit_post', (int) $request['id']);

    register_rest_route('streekomroep/v1', '/fragments/(?P<id>\d+)/video', [
        [
            'methods' => 'GET',
            'permission_callback' => $can_edit,
            'args' => ['url' => ['type' => 'string', 'required' => true]],
            'callback' => function (WP_REST_Request $request) {
                // Asks Bunny first, so opening a fragment refreshes the copy for the pages. Without an answer the panel uses the copy.
                $video = VideoRenderer::resolveVideo($request['url'], fresh: true);
                $state = match (true) {
                    !$video => 'unknown',
                    $video->isAvailable() => 'ready',
                    $video->hasFailed() => 'failed',
                    default => 'processing',
                };

                return $state === 'ready' ? ['state' => $state, 'sources' => $video->getSources(), 'poster' => $video->getThumbnail()] : ['state' => $state];
            },
        ],
        [
            'methods' => 'POST',
            'permission_callback' => fn (WP_REST_Request $request) => $can_edit($request) && current_user_can('upload_files'),
            'args' => ['title' => ['type' => 'string', 'required' => true, 'minLength' => 1]],
            'callback' => function (WP_REST_Request $request) {
                $credentials = BunnyClient::getCredentials('fragmenten');
                $upload = $credentials?->apiKey ? (new BunnyClient($credentials))->createUpload(sanitize_text_field($request['title']) ?: 'Fragment') : null;
                return $upload ?? new WP_Error('zw_bunny_create', 'Bunny kon de video niet aanmaken. Controleer de Bunny-instellingen voor fragmenten.', ['status' => 502]);
            },
        ],
    ]);
});

// A replaced fragment video moves to the Prullenbak collection in Bunny. Only the fragment library: TV gemist reads the show collections.
add_action('update_postmeta', function (int $meta_id, int $post_id, string $meta_key) {
    // Not for revisions: a preview saves the new link there while the fragment still plays the old one.
    if ($meta_key !== 'fragment_url' || get_post_type($post_id) !== 'fragment') {
        return;
    }

    $id = BunnyClient::parseUrl(trim((string) get_post_meta($post_id, $meta_key, true)));
    if ($id && $id->libraryId === BunnyClient::getCredentials('fragmenten')?->libraryId) {
        wp_schedule_single_event(time(), 'zw_fragment_trash_video', [$id->videoId]);
    }
}, 10, 3);

add_action('zw_fragment_trash_video', function (string $videoId) {
    // Skip a video that a fragment still uses: this one after a failed or undone save, or a rewritten link to the same video.
    $used = get_posts(['post_type' => 'fragment', 'post_status' => 'any', 'fields' => 'ids', 'numberposts' => 1, 'meta_key' => 'fragment_url', 'meta_value' => $videoId, 'meta_compare' => 'LIKE']);
    if (!$used && $credentials = BunnyClient::getCredentials('fragmenten')) {
        (new BunnyClient($credentials))->trash($videoId);
    }
});
