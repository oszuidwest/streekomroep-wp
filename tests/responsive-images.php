<?php

/**
 * Regression coverage for missing responsive-image sources and the main image of an article.
 */

require __DIR__ . '/../vendor/autoload.php';

// Core itself decides whether an image in the text can still get high priority.
define('ABSPATH', __DIR__ . '/../vendor/roots/wordpress-no-content/');
foreach (['plugin', 'shortcodes', 'media'] as $file) {
    require ABSPATH . 'wp-includes/' . $file . '.php';
}

function zw_imgproxy($src, $width, $height): string
{
    return sprintf('%s?w=%d&h=%d', $src, $width, $height);
}

$loader = new \Twig\Loader\FilesystemLoader(__DIR__ . '/../templates');
$twig = new \Twig\Environment($loader, ['autoescape' => false, 'strict_variables' => false]);

$calls = [];
$twig->addFilter(new \Twig\TwigFilter('imgproxy', function ($src, $width, $height) use (&$calls) {
    $calls[] = 'imgproxy';
    return zw_imgproxy($src, $width, $height);
}));
$twig->addFunction(new \Twig\TwigFunction('function', fn ($name, ...$args) => $name(...$args)));
$twig->addFunction(new \Twig\TwigFunction('responsive_image_srcset_widths', function (...$args) use (&$calls) {
    $calls[] = 'srcset';
    return \Streekomroep\ResponsiveImage::srcsetForWidths(...$args);
}));

$template = $twig->createTemplate(<<<'TWIG'
{% import 'partial/responsive-image.twig' as responsive %}
{{ responsive.source(src, 320, 180, '100vw', '(min-width: 640px)') }}
{{ responsive.render(src, 320, 180, '100vw', 'Alt text', 'image') }}
TWIG);

$featured = $twig->createTemplate(<<<'TWIG'
{% import 'partial/responsive-image.twig' as responsive %}
{{ responsive.featured({thumbnail: {src: src}}) }}
TWIG);

$missing = $template->render(['src' => null]) . $featured->render(['src' => null]);
if (trim($missing) !== '' || $calls !== []) {
    fwrite(STDERR, 'Missing image sources must not render markup or call imgproxy.' . PHP_EOL);
    exit(1);
}

$present = html_entity_decode($template->render(['src' => 'https://example.test/image.jpg']));
if (
    !str_contains($present, '<source ')
    || !str_contains($present, '<img ')
    // Without widths: half (192 at least), one and two times the slot.
    || !str_contains($present, 'image.jpg?w=192&h=108 192w, https://example.test/image.jpg?w=320&h=180 320w, https://example.test/image.jpg?w=640&h=360 640w"')
    || $calls !== ['srcset', 'srcset', 'imgproxy']
) {
    fwrite(STDERR, 'Valid image sources must keep rendering responsive markup.' . PHP_EOL);
    exit(1);
}

if (!wp_high_priority_element_flag()) {
    fwrite(STDERR, 'Other images and a missing main image must leave high priority to an image in the text.' . PHP_EOL);
    exit(1);
}

$main = html_entity_decode($featured->render(['src' => 'main.jpg']));
if (
    !str_contains($main, 'loading="eager"')
    || !str_contains($main, 'fetchpriority="high"')
    || wp_high_priority_element_flag()
) {
    fwrite(STDERR, 'The main image must load eagerly and be the only one with high priority.' . PHP_EOL);
    exit(1);
}

// Phones need up to 1320 pixels. Every file is exactly 16:9, or the page shifts when it loads.
if (!str_contains($main, 'srcset="main.jpg?w=480&h=270 480w, main.jpg?w=960&h=540 960w, main.jpg?w=1344&h=756 1344w, main.jpg?w=1920&h=1080 1920w"')) {
    fwrite(STDERR, 'The main image must come in 480, 960, 1344 and 1920 pixels wide.' . PHP_EOL);
    exit(1);
}

echo 'OK: responsive images skip missing sources, and the main image fits phones and has high priority' . PHP_EOL;
