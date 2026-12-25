<?php

/**
 * Regression coverage for missing responsive-image sources, and for the main image of an article:
 * the file each screen downloads and which image gets high priority.
 */

require __DIR__ . '/../vendor/autoload.php';

$loader = new \Twig\Loader\FilesystemLoader(__DIR__ . '/../templates');
$twig = new \Twig\Environment($loader, ['autoescape' => false, 'strict_variables' => false]);

$callFunction = new \Twig\TwigFunction('function', fn ($name, ...$args) => $name(...$args));
$twig->addFunction($callFunction);

$calls = [];
$twig->addFilter(new \Twig\TwigFilter('imgproxy', function ($src, $width, $height) use (&$calls) {
    $calls[] = 'imgproxy';
    return sprintf('%s?w=%d&h=%d', $src, $width, $height);
}));
$twig->addFunction(new \Twig\TwigFunction('responsive_image_srcset', function () use (&$calls) {
    $calls[] = 'srcset';
    return 'https://example.test/image.jpg 1x';
}));
$twig->addFunction(new \Twig\TwigFunction('responsive_image_srcset_widths', function () use (&$calls) {
    $calls[] = 'source-srcset';
    return 'https://example.test/image.jpg 1x';
}));

$template = $twig->createTemplate(<<<'TWIG'
{% import 'partial/responsive-image.twig' as responsive %}
{{ responsive.source(src, 320, 180, '100vw', '(min-width: 640px)') }}
{{ responsive.render(src, 320, 180, '100vw', 'Alt text', 'image') }}
TWIG);

$missing = trim($template->render(['src' => null]));
if ($missing !== '' || $calls !== []) {
    fwrite(STDERR, 'Missing image sources must not render markup or call imgproxy.' . PHP_EOL);
    exit(1);
}

$present = $template->render(['src' => 'https://example.test/image.jpg']);
if (
    !str_contains($present, '<source ')
    || !str_contains($present, '<img ')
    || $calls !== ['source-srcset', 'srcset', 'imgproxy']
) {
    fwrite(STDERR, 'Valid image sources must keep rendering responsive markup.' . PHP_EOL);
    exit(1);
}

$failures = [];
$check = function (bool $ok, string $message) use (&$failures): void {
    if (!$ok) {
        $failures[] = $message;
    }
};

// The real core functions decide which image in the text gets fetchpriority="high".
$core = __DIR__ . '/../vendor/roots/wordpress-no-content/wp-includes';
define('ABSPATH', dirname($core) . '/');
define('WPINC', 'wp-includes');
foreach (
    [
        'compat-utf8.php', 'utf8.php', 'html-api/html5-named-character-references.php', 'compat.php', 'load.php', 'plugin.php',
        'formatting.php', 'functions.php', 'kses.php', 'shortcodes.php', 'block-template-utils.php', 'media.php',
    ] as $file
) {
    require_once $core . '/' . $file;
}

// Stand-ins for the database, the main query and functions.php.
add_filter('pre_option_blog_charset', fn () => 'UTF-8');
// Core counts images over the whole request and lazy-loads from the fourth on. The cases below share one request.
add_filter('wp_omit_loading_attr_threshold', fn () => 99);

function in_the_loop(): bool
{
    return true;
}

function is_main_query(): bool
{
    return true;
}

function zw_imgproxy($src, $width, $height): string
{
    return sprintf('%s?w=%d&h=%d', $src, $width, $height);
}

$loader = new \Twig\Loader\ChainLoader([
    new \Twig\Loader\ArrayLoader([
        'base.twig' => '{% block content %}{% endblock %}',
        'partial/tag-region.twig' => '',
        'partial/tag-fragment-type.twig' => '',
        'partial/byline.twig' => '',
        'partial/socialshare.twig' => '',
    ]),
    $loader,
]);
$twig = new \Twig\Environment($loader, ['autoescape' => false, 'strict_variables' => false]);
$twig->addFilter(new \Twig\TwigFilter('imgproxy', 'zw_imgproxy'));
$twig->addFunction($callFunction);
$twig->addFunction(new \Twig\TwigFunction('responsive_image_srcset', [\Streekomroep\ResponsiveImage::class, 'srcset']));
$twig->addFunction(new \Twig\TwigFunction('responsive_image_srcset_widths', [\Streekomroep\ResponsiveImage::class, 'srcsetForWidths']));

$makeArticle = fn (?array $thumbnail, bool $playerFirst = false) => new class ($thumbnail, $playerFirst) {
    public int $id = 1;
    public string $class = '';
    public string $title = 'Titel';

    public function __construct(public ?array $thumbnail, private bool $playerFirst)
    {
    }

    public function date(): string
    {
        return '';
    }

    public function meta(): bool
    {
        return $this->playerFirst;
    }

    // Timber filters the text when the template prints it, so after the main image.
    public function content(): string
    {
        return wp_filter_content_tags('<p>Tekst</p><img src="/tekst.jpg" width="1024" height="576" alt="">', 'the_content');
    }
};

$photo = ['src' => 'https://example.test/hero.jpg', 'alt' => 'Foto'];
$player = '<video-player></video-player>';
foreach (
    [
        'article with a photo' => ['single.twig', $makeArticle($photo), null, 'hero.jpg'],
        'article with a photo and a player below the text' => ['single.twig', $makeArticle($photo), $player, 'hero.jpg'],
        'article whose player is unavailable' => ['single.twig', $makeArticle($photo, true), null, 'hero.jpg'],
        'article without a photo' => ['single.twig', $makeArticle(null), null, 'tekst.jpg'],
        'fragment whose player is unavailable' => ['single-fragment.twig', $makeArticle($photo), null, 'hero.jpg'],
    ] as $label => [$template, $article, $embed, $expected]
) {
    wp_high_priority_element_flag(true);
    $tags = new WP_HTML_Tag_Processor($twig->render($template, ['post' => $article, 'embed' => $embed]));
    $actual = [];
    while ($tags->next_tag('img')) {
        if ($tags->get_attribute('fetchpriority') === 'high') {
            $actual[] = basename(parse_url($tags->get_attribute('src'), PHP_URL_PATH));
        }
    }
    $check($actual === [$expected], sprintf('%s: high priority is on [%s], expected [%s].', $label, implode(', ', $actual), $expected));
}

// Browsers take the narrowest file that covers the image at the density of the screen.
$tags = new WP_HTML_Tag_Processor($twig->render('single.twig', ['post' => $makeArticle($photo)]));
$tags->next_tag('img');
preg_match_all('/\?w=(\d+)&h=(\d+) \1w/', $tags->get_attribute('srcset'), $candidates);
foreach (
    [
        [375, 2, 960], [360, 3, 1344], [412, 2.625, 1344], [390, 3, 1344], [430, 3, 1344], [440, 3, 1344],
        [820, 2, 1920], [1366, 1, 960], [1440, 2, 1920],
    ] as [$viewport, $density, $expected]
) {
    $wideEnough = array_filter($candidates[1], fn ($width) => $width >= min($viewport, 960) * $density);
    $actual = $wideEnough ? min($wideEnough) : 'none';
    $check($actual == $expected, sprintf('A %d px screen with density %s gets the %s file, expected %d.', $viewport, $density, $actual, $expected));
}
$check(
    array_map(fn ($width) => $width / 16 * 9, $candidates[1]) == $candidates[2],
    'Every file of the main image must be exactly 16:9, or the page shifts when it loads.'
);

if ($failures !== []) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}

echo 'OK: responsive images skip missing sources, the main image fits phones and only one image gets high priority' . PHP_EOL;
