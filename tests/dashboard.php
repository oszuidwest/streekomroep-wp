<?php

/**
 * Tests that four core dashboard widgets are removed from the context core registers them in, and Activity stays.
 *
 * Run with: composer test:dashboard
 */

$core = __DIR__ . '/../vendor/roots/wordpress-no-content/wp-includes';
define('ABSPATH', dirname($core) . '/');
require_once $core . '/plugin.php';
require_once $core . '/class-wp-walker.php';
require_once $core . '/formatting.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require __DIR__ . '/../lib/dashboard.php';

// WP_Screen::get() calls these while it builds and reuses the dashboard screen.
function post_type_exists(): bool
{
    return false;
}

function get_current_screen(): null
{
    return null;
}

function taxonomy_exists(): bool
{
    return false;
}

// The contexts wp_dashboard_setup() in core gives these widgets.
$GLOBALS['wp_meta_boxes'] = [ // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
    'dashboard' => [
        'normal' => ['core' => ['dashboard_site_health' => [], 'dashboard_right_now' => [], 'dashboard_activity' => []]],
        'side' => ['core' => ['dashboard_quick_press' => [], 'dashboard_primary' => []]],
    ],
];

do_action('wp_dashboard_setup');

$expected = [
    'normal' => ['dashboard_site_health' => false, 'dashboard_right_now' => false, 'dashboard_activity' => []],
    'side' => ['dashboard_quick_press' => false, 'dashboard_primary' => false],
];
$actual = array_map(fn ($context) => $context['core'], $GLOBALS['wp_meta_boxes']['dashboard']);

if ($actual !== $expected) {
    fwrite(STDERR, sprintf("expected %s\ngot      %s\n", json_encode($expected), json_encode($actual)));
    exit(1);
}

echo 'OK: At a Glance, Site Health, Quick Draft and Events and News are removed, Activity stays' . PHP_EOL;
