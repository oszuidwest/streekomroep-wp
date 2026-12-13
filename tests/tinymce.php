<?php

/**
 * Tests that the classic editor and ACF WYSIWYG fields paste as plain text, without a button to switch it off.
 *
 * Run with: composer test:tinymce
 */

require __DIR__ . '/../vendor/autoload.php';

$core = __DIR__ . '/../vendor/roots/wordpress-no-content/wp-includes';
define('ABSPATH', dirname($core) . '/');
require_once $core . '/plugin.php';
require __DIR__ . '/../lib/tinymce.php';

$cases = [
    'pasting is plain text' => [['wpautop' => false, 'paste_as_text' => true], apply_filters('tiny_mce_before_init', ['wpautop' => false])],
    // The second toolbar of the classic editor and of ACF's full WYSIWYG toolbar.
    'the paste-as-text button is gone, the rest keeps its order' => [
        ['strikethrough', 'hr', 'forecolor', 'removeformat', 'charmap'],
        apply_filters('mce_buttons_2', ['strikethrough', 'hr', 'forecolor', 'pastetext', 'removeformat', 'charmap']),
    ],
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

echo 'OK: TinyMCE pastes plain text by default and has no paste-as-text button' . PHP_EOL;
