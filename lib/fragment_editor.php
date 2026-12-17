<?php

/**
 * The Bunny Media panel of the fragment editor (assets/fragment-panel.jsx). A video upload goes
 * from the browser straight to Bunny Stream over TUS, so the file passes neither PHP nor
 * Cloudflare's request size limit, and the API key stays here: the browser only gets a
 * signature for the one video it uploads.
 */

use Streekomroep\BunnyClient;
use Streekomroep\VideoRenderer;

// The panel needs the block editor, also where the Classic Editor plugin is active.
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

    register_rest_route('streekomroep/v1', '/fragments/(?P<id>\d+)/upload', [
        'methods' => 'POST',
        'permission_callback' => fn (WP_REST_Request $request) => $can_edit($request) && current_user_can('upload_files'),
        'args' => ['title' => ['type' => 'string', 'required' => true, 'minLength' => 1]],
        'callback' => 'zw_fragment_start_upload',
    ]);

    register_rest_route('streekomroep/v1', '/fragments/(?P<id>\d+)/video', [
        'methods' => 'GET',
        'permission_callback' => $can_edit,
        'args' => ['url' => ['type' => 'string', 'required' => true]],
        'callback' => 'zw_fragment_video_state',
    ]);
});

/** Creates the video in the fragments library and signs its upload for a day. */
function zw_fragment_start_upload(WP_REST_Request $request): array|WP_Error
{
    $credentials = BunnyClient::getCredentials((int) get_field('bunny_cdn_library_id_fragmenten', 'option'));
    $title = sanitize_text_field($request['title']) ?: 'Fragment';
    $videoId = $credentials?->apiKey ? (new BunnyClient($credentials))->createVideo($title) : null;
    if (!$videoId) {
        return new WP_Error('zw_bunny_create', 'Bunny kon de video niet aanmaken. Controleer de Bunny-instellingen voor fragmenten.', ['status' => 502]);
    }

    $expire = time() + DAY_IN_SECONDS;
    return [
        'libraryId' => $credentials->libraryId,
        'videoId' => $videoId,
        'title' => $title,
        'expire' => $expire,
        'signature' => hash('sha256', $credentials->libraryId . $credentials->apiKey . $expire . $videoId),
        'url' => 'https://player.mediadelivery.net/play/' . $credentials->libraryId . '/' . $videoId,
    ];
}

/** Tells the panel whether Bunny can play the video behind a link yet. */
function zw_fragment_video_state(WP_REST_Request $request): array
{
    $video = VideoRenderer::resolveVideo($request['url']);
    $state = match (true) {
        !$video => 'unknown',
        $video->isAvailable() => 'ready',
        $video->hasFailed() => 'failed',
        default => 'processing',
    };

    return ['state' => $state];
}
