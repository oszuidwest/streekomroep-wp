<?php

/**
 * Bunny Media panel of the fragment editor.
 *
 * Videos upload from the browser to Bunny Stream with a signed ticket; the API key stays on the server.
 */

use Streekomroep\BunnyClient;
use Streekomroep\VideoRenderer;

// Fragments always use the block editor.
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
            'callback' => 'zw_fragment_video_state',
        ],
        [
            'methods' => 'POST',
            'permission_callback' => fn (WP_REST_Request $request) => $can_edit($request) && current_user_can('upload_files'),
            'args' => ['title' => ['type' => 'string', 'required' => true, 'minLength' => 1]],
            'callback' => 'zw_fragment_start_upload',
        ],
    ]);
});

/** Creates a Bunny video and returns its signed upload. */
function zw_fragment_start_upload(WP_REST_Request $request): array|WP_Error
{
    $credentials = BunnyClient::getCredentials(ZW_BUNNY_LIBRARY_FRAGMENTS);
    $title = sanitize_text_field($request['title']) ?: 'Fragment';
    $upload = $credentials?->apiKey ? (new BunnyClient($credentials))->createUpload($title) : null;
    return $upload ?? new WP_Error('zw_bunny_create', 'Bunny kon de video niet aanmaken. Controleer de Bunny-instellingen voor fragmenten.', ['status' => 502]);
}

/** Returns the state of a linked Bunny video, with preview sources once it is ready. */
function zw_fragment_video_state(WP_REST_Request $request): array
{
    $video = VideoRenderer::resolveVideo($request['url']);
    $state = match (true) {
        !$video => 'unknown',
        $video->isAvailable() => 'ready',
        $video->hasFailed() => 'failed',
        default => 'processing',
    };

    return $state === 'ready' ? ['state' => $state, 'sources' => $video->getSources(), 'poster' => $video->getThumbnail()] : ['state' => $state];
}
