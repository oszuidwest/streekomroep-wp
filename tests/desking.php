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

$front_page = '<!-- wp:streekomroep/top-stories /-->';
$html = '<h2>Top stories</h2>';
// Stands in for do_blocks(), at the priority of core and added before the filter of the theme.
add_filter('the_content', fn (string $content) => str_replace($front_page, $html, $content), 9);
require __DIR__ . '/../lib/desking.php';

// Core's controllers for pages, revisions and autosaves call the_content directly in the method with this name.
$controller = new class {
    public function prepare_item_for_response(string $content, WP_REST_Request $request): array
    {
        // A plugin that renders the page during the same request.
        $plugin = fn () => apply_filters('the_content', $content);

        return ['plugin' => $plugin(), 'rendered' => apply_filters('the_content', $content)];
    }
};
$respond = function (string $content, ?string $context) use ($controller): array {
    $request = new WP_REST_Request('GET', '/');
    $request->set_query_params(array_filter(['context' => $context]));

    return $controller->prepare_item_for_response($content, $request);
};

$edit = $respond($front_page, 'edit');
$cases = [
    'front page for the editor' => ['', $edit['rendered']],
    'plugin during a request of the editor' => [$html, $edit['plugin']],
    'front page in the view context' => [$html, $respond($front_page, 'view')['rendered']],
    'front page without a context' => [$html, $respond($front_page, null)['rendered']],
    'article for the editor' => ['<p>Text</p>', $respond('<p>Text</p>', 'edit')['rendered']],
    'the site' => [$html, apply_filters('the_content', $front_page)],
];
foreach ($cases as $label => [$expected, $actual]) {
    if ($actual !== $expected) {
        fprintf(STDERR, "%s: expected %s, got %s\n", $label, json_encode($expected), json_encode($actual));
        exit(1);
    }
}

echo 'OK: the editor gets no rendered Desking blocks, everything else does' . PHP_EOL;
