<?php

/**
 * Tests that requests share compiled Twig templates, and never get an outdated one or an error from the cache.
 *
 * Run with: composer test:twig-cache
 */

require __DIR__ . '/../vendor/autoload.php';

use Streekomroep\TwigCache;

$root = $argv[1] ?? sys_get_temp_dir() . '/twig-cache-' . bin2hex(random_bytes(6));
define('WP_CONTENT_DIR', $root . '/wp-content');

function get_template_directory(): string
{
    return $GLOBALS['root'] . '/theme';
}

// PHP declares a compiled template once per process, so each request is a new process that runs this file.
if (isset($argv[1])) {
    $loader = new \Twig\Loader\FilesystemLoader('templates', get_template_directory());
    $cache = new TwigCache();
    $html = (new \Twig\Environment($loader, ['cache' => $cache, 'auto_reload' => true]))->render('page.twig');
    if (isset($argv[2])) {
        $cache->removeOldBuilds();
    }
    echo $html, class_exists(\Twig\Compiler::class, false) ? ', compiled' : ', from cache';
    exit;
}

$request = fn (string ...$args): string => (string) shell_exec(implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, __FILE__, $root, ...$args])));
$write = function (string $file, string $content, int $time): void {
    is_dir(dirname($file)) || mkdir(dirname($file), recursive: true);
    file_put_contents($file, $content);
    touch($file, $time);
};
$template = get_template_directory() . '/templates/page.twig';
$autoload = get_template_directory() . '/vendor/composer/autoload_real.php';
$site = get_template_directory() . '/src/Site.php';
$folder = WP_CONTENT_DIR . '/cache/streekomroep-twig';

$failures = [];
$check = function (string $label, mixed $expected, mixed $actual) use (&$failures): void {
    if ($actual !== $expected) {
        $failures[] = sprintf('%s: expected %s, got %s', $label, json_encode($expected), json_encode($actual));
    }
};

$now = time();
$write($template, 'one', $now - 900);
$write($autoload, '', $now - 800);
$write($site, '', $now - 900);
$check('first request', 'one, compiled', $request());
$check('second request', 'one, from cache', $request());

// An edit on the server is newer than the compiled template. The compiled copy must be older to see the difference.
array_map(fn ($file) => touch($file, $now - 700), glob($folder . '/*/*/*.php'));
$write($template, 'two', $now - 600);
$check('edited template', 'two, compiled', $request());

// The files of a deploy keep their build time, so this template is older than the compiled one.
$write($template, 'three', $now - 500);
$write($autoload, '', $now - 400);
$check('deployed template', 'three, compiled', $request());
$check('second request after a deploy', 'three, from cache', $request());

$write($site, '', $now - 300);
$check('edited Site.php', 'three, compiled', $request());

$check('builds before the cleanup', 3, count(glob($folder . '/*')));
$check('cleanup', 'three, from cache', $request('cleanup'));
$check('builds after the cleanup', [$folder . '/' . ($now - 300)], glob($folder . '/*'));
$check('request after the cleanup', 'three, from cache', $request());

// The outdated copy stays on disk when PHP may not replace it.
array_map(fn ($file) => touch($file, $now - 200), glob($folder . '/*/*/*.php'));
$write($template, 'four', $now - 100);
array_map(fn ($dir) => chmod($dir, 0555), glob($folder . '/*/*'));
$check('edited template without write access', 'four, compiled', $request());
array_map(fn ($dir) => chmod($dir, 0755), glob($folder . '/*/*'));

// A file in place of the folder blocks writing, also for root.
\Timber\Loader::rrmdir($folder);
file_put_contents($folder, '');
$check('no cache folder', 'four, compiled', $request());

unlink($folder);
\Timber\Loader::rrmdir($root);

if ($failures) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}

echo "Twig cache tests passed.\n";
