<?php

/**
 * Tests that REST responses for editing leave the Desking blocks out of content.rendered, and that every other reader
 * still gets them: Yoast during a save, clients in the view context, the block renderer and the site itself.
 *
 * Run with: composer test:desking
 */

$core = __DIR__ . '/../vendor/roots/wordpress-no-content/wp-includes';
define('ABSPATH', dirname($core) . '/');
define('WPINC', 'wp-includes');
foreach (['plugin', 'load', 'functions', 'rest-api', 'class-wp-error', 'class-wp-http-response'] as $file) {
    require_once $core . '/' . $file . '.php';
}
foreach (['request', 'response', 'server'] as $class) {
    require_once $core . '/rest-api/class-wp-rest-' . $class . '.php';
}
// A warning must fail the test, whatever display_errors is set to.
set_error_handler(fn (int $errno, string $message) => throw new ErrorException($message, 0, $errno));
require __DIR__ . '/../lib/desking.php';

/** Renders a Desking block, another block and text outside blocks, each through the filter that render_block() applies. */
function render_blocks(): string
{
    $html = '';
    foreach (['streekomroep/top-stories', 'core/embed', null] as $name) {
        $html .= apply_filters('pre_render_block', null, ['blockName' => $name], null) ?? '[' . ($name ?? 'text') . ']';
    }

    return $html;
}
add_filter('the_content', render_blocks(...));

/** Answers a request the way WordPress does, with $callback as the endpoint. */
function answer(callable $callback, array $params = []): mixed
{
    $request = new WP_REST_Request('GET', '/');
    $request->set_query_params($params);
    $respond = new ReflectionMethod(WP_REST_Server::class, 'respond_to_request');

    return $respond->invoke(new WP_REST_Server(), $request, '/', ['callback' => $callback], null)->get_data();
}

$render = fn () => apply_filters('the_content', '');
// Yoast renders the content on wp_insert_post. WordPress sets the edit context after that, if the client did not.
$yoast = null;
add_action('wp_insert_post', function () use (&$yoast, $render) {
    $yoast = $render();
});
$save = function (WP_REST_Request $request) use (&$yoast, $render) {
    do_action('wp_insert_post');
    $request->set_param('context', 'edit');

    return [$yoast, $render()];
};

$full = '[streekomroep/top-stories][core/embed][text]';
$without = '[core/embed][text]';
$cases = [
    'reading for editing leaves out only the Desking blocks' => [$without, answer($render, ['context' => 'edit'])],
    'reading in the view context' => [$full, answer($render, ['context' => 'view'])],
    'reading without a context' => [$full, answer($render)],
    'saving: Yoast gets the blocks, the response does not' => [[$full, $without], answer($save)],
    'saving with the edit context in the URL' => [[$full, $without], answer($save, ['context' => 'edit'])],
    'the block renderer, which always has the edit context' => [$full, answer(render_blocks(...), ['context' => 'edit'])],
    'rendering after a request for editing, in the same process' => [$full, $render()],
];

$failures = [];
foreach ($cases as $label => [$expected, $actual]) {
    if ($actual !== $expected) {
        $failures[] = sprintf("%s:\n  expected %s\n  got      %s", $label, json_encode($expected), json_encode($actual));
    }
}

if ($failures) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}

echo 'OK: the editor gets no rendered Desking blocks, everything else does' . PHP_EOL;
