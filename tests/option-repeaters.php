<?php

/**
 * Tests that a repeater on a settings page is loaded and saved with one query per repeater, with the same values.
 *
 * Run with: composer test:option-repeaters
 */

define('ABSPATH', __DIR__ . '/../vendor/roots/wordpress-no-content/');
define('WPINC', 'wp-includes');
foreach (['load', 'plugin', 'functions', 'class-wp-object-cache', 'cache'] as $file) {
    require ABSPATH . WPINC . '/' . $file . '.php';
}
require __DIR__ . '/../lib/option_repeaters.php';

/** Answers the queries of get_option() and wp_prime_option_caches() from an array. */
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The double replaces the database in this script.
$wpdb = new class {
    public string $options = 'wp_options';
    public array $rows = [];
    public array $queries = [];

    public function prepare(string $query, mixed ...$args): string
    {
        return vsprintf(str_replace('%s', "'%s'", $query), is_array($args[0]) ? $args[0] : $args);
    }

    public function get_results(string $query): array
    {
        $this->queries[] = $query;
        preg_match_all("/'([^']+)'/", $query, $names);
        $found = array_intersect_key($this->rows, array_flip($names[1]));
        return array_map(fn ($name, $value) => (object) ['option_name' => $name, 'option_value' => $value], array_keys($found), $found);
    }

    public function get_row(string $query): ?object
    {
        return $this->get_results($query)[0] ?? null;
    }
};
// ACF does not autoload its options.
add_filter('pre_wp_load_alloptions', fn () => []);
wp_cache_init();

// What ACF does with a repeater: name the subfields after the row, and pass every value through these filters.
$subfields = function (array $field, int $row): array {
    return array_map(fn ($sub) => ['name' => $field['name'] . '_' . $row . '_' . $sub['name']] + $sub, array_column($field['sub_fields'], null, 'name'));
};
$load = function (array $field): mixed {
    $value = get_option('options_' . $field['name'], null);
    return isset($field['sub_fields']) ? apply_filters('acf/load_value/type=repeater', $value, 'options', $field) : $value;
};
$save = function (mixed $value, array $field) use ($wpdb): void {
    if (isset($field['sub_fields'])) {
        $value = apply_filters('acf/update_value/type=repeater', $value, 'options', $field);
    }
    // update_option() compares with the stored value first, also for the field key.
    get_option('options_' . $field['name'], null);
    get_option('_options_' . $field['name'], null);
    $wpdb->rows['options_' . $field['name']] = (string) $value;
    $wpdb->rows['_options_' . $field['name']] = 'field_key';
};
add_filter('acf/load_value/type=repeater', function ($value, $post_id, $field) use ($load, $subfields) {
    return array_map(fn ($row) => array_map($load, $subfields($field, $row)), array_keys(array_fill(0, (int) $value, null)));
}, 10, 3);
add_filter('acf/update_value/type=repeater', function ($value, $post_id, $field) use ($save, $subfields) {
    foreach ($value as $row => $values) {
        array_map($save, $values, $subfields($field, $row));
    }
    return count($value);
}, 10, 3);

$shows = ['name' => 'tv_week_shows', 'sub_fields' => [['name' => 'dag'], ['name' => 'naam_override']]];
$weeks = ['name' => 'tv_week', 'sub_fields' => [['name' => 'tv_week_start'], $shows]];
$week = fn (string $start) => [
    'tv_week_start' => $start,
    'tv_week_shows' => array_map(fn ($day) => ['dag' => $day, 'naam_override' => ''], ['maandag', 'dinsdag', 'woensdag', 'donderdag', 'vrijdag']),
];
$schedule = [$week('20270104'), $week('20270111'), $week('20270118')];

$failures = [];
$check = function (string $label, mixed $expected, mixed $actual) use (&$failures): void {
    if ($actual !== $expected) {
        $failures[] = sprintf("%s:\n  expected %s\n  got      %s", $label, json_encode($expected), json_encode($actual));
    }
};
$queries = function (callable $run) use ($wpdb): int {
    $wpdb->queries = [];
    $run();
    return count($wpdb->queries);
};

// One query for the rows of tv_week and one for the shows of each week, plus tv_week itself and its field key.
$check('queries to save 3 new weeks', 6, $queries(fn () => $save($schedule, $weeks)));
wp_cache_init();
$check('queries to save 3 weeks and add one', 7, $queries(fn () => $save([...$schedule, $week('20270125')], $weeks)));

$save($schedule, $weeks);
wp_cache_init();
$loaded = null;
$check('queries to load 3 weeks', 5, $queries(function () use (&$loaded, $load, $weeks) {
    $loaded = $load($weeks);
}));
$check('loaded values', $schedule, $loaded);
$check('field keys read by a load', [], preg_grep("/'_options_/", $wpdb->queries));
$check('queries when the options are cached', 0, $queries(fn () => $load($weeks)));

$save([], $weeks);
wp_cache_init();
$check('queries to load an empty schedule', 1, $queries(fn () => $load($weeks)));

// The repeaters of a post are post meta, which WordPress already loads at once.
$check('queries for a repeater of a post', 0, $queries(fn () => zw_prime_repeater_options('3', 123, $weeks)));

if ($failures) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}

echo 'OK: a repeater on a settings page loads and saves with one query per repeater' . PHP_EOL;
