<?php

/**
 * Tests that the options of all rows of a repeater on a settings page are read together before ACF needs them.
 *
 * Run with: composer test:option-repeaters
 */

require __DIR__ . '/../vendor/roots/wordpress-no-content/wp-includes/plugin.php';

/** Records the option names of each call. */
function wp_prime_option_caches(array $options): void
{
    $GLOBALS['batches'][] = $options;
}

// ACF handles the rows at priority 10. Return what is ready by then: the value and the option names.
$acf = fn ($value) => [$value, $GLOBALS['batches']];
add_filter('acf/load_value/type=repeater', $acf);
add_filter('acf/update_value/type=repeater', $acf);
require __DIR__ . '/../lib/option_repeaters.php';

$weeks = ['name' => 'tv_week', 'sub_fields' => [['name' => 'tv_week_start'], ['name' => 'tv_week_shows']]];
$shows = ['name' => 'tv_week_0_tv_week_shows', 'sub_fields' => [['name' => 'dag']]];
$cases = [
    'load' => ['load', '2', 'options', $weeks, [['options_tv_week_0_tv_week_start', 'options_tv_week_0_tv_week_shows', 'options_tv_week_1_tv_week_start', 'options_tv_week_1_tv_week_shows']]],
    'load a nested repeater' => ['load', '1', 'options', $shows, [['options_tv_week_0_tv_week_shows_0_dag']]],
    // A save also compares the field key that ACF stores next to each value.
    'save' => ['update', [['dag' => 'maandag'], ['dag' => 'dinsdag']], 'options', $shows, [['options_tv_week_0_tv_week_shows_0_dag', '_options_tv_week_0_tv_week_shows_0_dag', 'options_tv_week_0_tv_week_shows_1_dag', '_options_tv_week_0_tv_week_shows_1_dag']]],
    'load without rows' => ['load', '', 'options', $weeks, []],
    // The repeaters of a post are post meta, which WordPress already loads at once.
    'load from a post' => ['load', '2', 123, $weeks, []],
];
foreach ($cases as $label => [$event, $value, $source, $field, $expected]) {
    $batches = [];
    $actual = apply_filters('acf/' . $event . '_value/type=repeater', $value, $source, $field);
    if ($actual !== [$value, $expected]) {
        fprintf(STDERR, "%s:\n  expected %s\n  got      %s\n", $label, json_encode([$value, $expected]), json_encode($actual));
        exit(1);
    }
}

echo 'OK: the options of a repeater on a settings page are read together before ACF needs them' . PHP_EOL;
