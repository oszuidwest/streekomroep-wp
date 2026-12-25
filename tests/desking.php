<?php

/**
 * Tests that the REST controllers do not render the Desking blocks for the editor, and that every other caller gets them.
 *
 * Run with: composer test:desking
 */

$core = __DIR__ . '/../vendor/roots/wordpress-no-content/wp-includes';
define('ABSPATH', dirname($core) . '/');
require $core . '/plugin.php';
require $core . '/rest-api/class-wp-rest-request.php';
// A warning must fail the test, whatever display_errors is set to.
set_error_handler(fn (int $errno, string $message) => throw new ErrorException($message, 0, $errno));
require __DIR__ . '/../lib/desking.php';

$front_page = '<!-- wp:streekomroep/top-stories /-->';
// Core's controllers for pages, revisions and autosaves call the_content directly in the method with this name.
$controller = new class {
    public string $plugin;

    public function prepare_item_for_response(string $content, WP_REST_Request $request): string
    {
        // A plugin that renders the page during the same request.
        $this->plugin = (fn () => apply_filters('the_content', $content))();

        return apply_filters('the_content', $content);
    }
};
$respond = function (string $content, ?string $context) use ($controller): string {
    $request = new WP_REST_Request('GET', '/');
    $request->set_query_params(array_filter(['context' => $context]));

    return $controller->prepare_item_for_response($content, $request);
};

$cases = [
    'front page for the editor' => ['', $respond($front_page, 'edit')],
    'plugin during a request of the editor' => [$front_page, $controller->plugin],
    'front page in the view context' => [$front_page, $respond($front_page, 'view')],
    'front page without a context' => [$front_page, $respond($front_page, null)],
    'article for the editor' => ['<p>Text</p>', $respond('<p>Text</p>', 'edit')],
    'the site' => [$front_page, apply_filters('the_content', $front_page)],
];
foreach ($cases as $label => [$expected, $actual]) {
    if ($actual !== $expected) {
        fprintf(STDERR, "%s: expected %s, got %s\n", $label, json_encode($expected), json_encode($actual));
        exit(1);
    }
}

echo 'OK: the editor gets no rendered Desking blocks, everything else does' . PHP_EOL;
