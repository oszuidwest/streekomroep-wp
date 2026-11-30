<?php

/**
 * Regression coverage for explicit escaping in frontend templates.
 *
 * Timber autoescaping is disabled; covered sinks must escape their own text.
 */

require __DIR__ . '/../vendor/autoload.php';

// Mirror WP's protocol allowlist so javascript: assertions exercise esc_url().
function esc_url(string $url): string
{
    $scheme = parse_url($url, PHP_URL_SCHEME);
    if ($scheme === false || (is_string($scheme) && !in_array(strtolower($scheme), ['http', 'https'], true))) {
        return '';
    }

    return htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
}

function get_post_type_archive_link(string $post_type): string
{
    return 'https://example.test/' . $post_type;
}

// The test only needs base.twig's content block.
$loader = new \Twig\Loader\ChainLoader([
    new \Twig\Loader\ArrayLoader(['base.twig' => '{% block content %}{% endblock %}']),
    new \Twig\Loader\FilesystemLoader(__DIR__ . '/../templates'),
]);

// Matches Timber's production defaults: no autoescaping, lenient variables.
$twig = new \Twig\Environment($loader, ['autoescape' => false, 'strict_variables' => false]);
$twig->addFunction(new \Twig\TwigFunction('function', fn ($name, ...$args) => $name(...$args)));
$twig->addFunction(new \Twig\TwigFunction('icon', fn () => ''));
$twig->addFilter(new \Twig\TwigFilter('plain', fn (?string $text) => html_entity_decode((string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
$twig->addFilter(new \Twig\TwigFilter('imgproxy', fn ($src, $width, $height) => $src . '?w=' . $width . '&h=' . $height));

$failures = [];

$check = function (string $label, string $html, array $unescaped, array $escaped) use (&$failures) {
    foreach ($unescaped as $needle) {
        if (str_contains($html, $needle)) {
            $failures[] = sprintf('%s: output contains unescaped %s', $label, $needle);
        }
    }

    foreach ($escaped as $needle) {
        if (!str_contains($html, $needle)) {
            $failures[] = sprintf('%s: output is missing %s', $label, $needle);
        }
    }
};

$xpath_for = function (string $html): DOMXPath {
    $document = new DOMDocument();
    $document->loadHTML($html, LIBXML_NOERROR | LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    return new DOMXPath($document);
};

// DOM queries distinguish data-volume from data-volume-control.
$check_hooks = function (string $label, string $html, array $attributes) use ($xpath_for, &$failures) {
    $xpath = $xpath_for($html);

    foreach ($attributes as $attribute) {
        if ($xpath->query(sprintf('//*[@%s]', $attribute))->length === 0) {
            $failures[] = sprintf('%s: output has no element carrying %s', $label, $attribute);
        }
    }
};

$check_byline = function (string $label, string $html, array $names) use ($xpath_for, &$failures) {
    $xpath = $xpath_for($html);
    $links = $xpath->query('//a');
    if ($links->length !== count($names)) {
        $failures[] = sprintf('%s: expected %d author links, got %d', $label, count($names), $links->length);
    }

    foreach ($names as $index => $name) {
        $link_text = $links->item($index) ? trim((string) preg_replace('/\s+/', ' ', $links->item($index)->textContent)) : '';

        if ($link_text !== $name) {
            $failures[] = sprintf('%s: author %d is missing or out of order', $label, $index + 1);
        }
    }

    // The flex gap supplies the space after each attached comma.
    if (preg_match('/\s,/', $xpath->document->textContent)) {
        $failures[] = sprintf('%s: whitespace precedes a comma separator', $label);
    }
};

$attribute_payload = '" onerror="alert(1)';
$text_payload = '<img src=x onerror=alert(1)>';
$script_payload = '<script>alert(2)</script>';
$protocol_payload = 'javascript:alert(3)';

$check(
    'author.twig',
    $twig->render('author.twig', [
        'author' => [
            'name' => $text_payload,
            'description' => $script_payload,
            'avatar' => 'https://example.test/author.jpg' . $attribute_payload,
        ],
        'posts' => [],
    ]),
    [$text_payload, $script_payload, '" onerror="'],
    ['&lt;img', '&lt;script&gt;', '&quot; onerror=&quot;']
);

$check(
    'index.twig (title)',
    $twig->render('index.twig', ['title' => $text_payload, 'posts' => []]),
    ['<img src=x'],
    ['&lt;img src=x']
);

$byline_html = $twig->render('partial/byline.twig', [
    'post' => [
        'authors' => [
            [
                'name' => 'Alice & Bob',
                'link' => 'https://example.test/author/alice' . $attribute_payload,
                'avatar' => 'https://example.test/alice.jpg' . $attribute_payload,
            ],
            [
                'name' => 'Carol <script>',
                'link' => 'https://example.test/author/carol',
                'avatar' => null,
            ],
            [
                'name' => 'Dave',
                'link' => 'https://example.test/author/dave',
                'avatar' => $protocol_payload,
            ],
            [
                'name' => 'Eve',
                'link' => 'https://example.test/author/eve',
                'avatar' => null,
            ],
        ],
    ],
    'class' => 'mb-6' . $attribute_payload,
]);

$check(
    'byline.twig (multiple authors)',
    $byline_html,
    ['<script>', '" onerror="', 'javascript:'],
    [
        'Alice &amp; Bob',
        'Carol &lt;script&gt;',
        '&quot; onerror=&quot;',
        '&quot;&#x20;onerror&#x3D;&quot;',
    ]
);
$check_byline('byline.twig (multiple authors)', $byline_html, ['Alice & Bob', 'Carol <script>', 'Dave', 'Eve']);

$avatar_slots = $xpath_for($byline_html)->query('//span[@aria-hidden="true"]/*');
if (
    $avatar_slots->length !== 4
    || array_map(fn ($index) => $avatar_slots->item($index)->nodeName, range(0, 3)) !== ['img', 'span', 'img', 'span']
) {
    $failures[] = 'byline.twig (multiple authors): avatar slots do not preserve author order';
}

$single_author_byline = $twig->render('partial/byline.twig', [
    'post' => [
        'authors' => [
            [
                'name' => 'Enige auteur',
                'link' => 'https://example.test/author/enige-auteur',
                'avatar' => null,
            ],
        ],
    ],
]);
$check_byline('byline.twig (single author fallback)', $single_author_byline, ['Enige auteur']);

$check(
    'fm-headshot.twig (attribute)',
    $twig->render('partial/fm-headshot.twig', [
        'photo' => [
            'src' => 'https://example.test/a.jpg' . $attribute_payload,
            'srcset' => 'https://example.test/b.jpg 2x' . $attribute_payload,
        ],
    ]),
    ['" onerror="'],
    []
);

$check(
    'fm-upcoming-card.twig (text)',
    $twig->render('partial/fm-upcoming-card.twig', [
        'card' => '',
        'muted' => '',
        'href' => 'https://example.test/show',
        'time' => '20:00',
        'label' => '',
        'title' => $text_payload,
        'names' => $script_payload,
        'photo' => null,
    ]),
    ['<img src=x', '<script>'],
    ['&lt;img src=x', '&lt;script&gt;']
);

// Cover every broadcast sink and detect double encoding.
$show = [
    'title' => $text_payload,
    'link' => 'https://example.test/show',
    'makers' => [
        [
            'name' => $attribute_payload,
            'photo' => ['src' => 'https://example.test/a.jpg', 'srcset' => 'https://example.test/b.jpg 2x'],
        ],
    ],
    'makers_label' => $script_payload,
];
$broadcast = [
    'name' => $text_payload,
    'start' => 1000,
    'end' => 2000,
    'start_time' => '20:00',
    'end_time' => '22:00',
    'label' => null,
    'show' => $show,
];

$fm_page_context = [
    'post' => ['id' => 1, 'class' => '', 'title' => 'Titel &amp; pagina'],
    'options' => ['radio_live_metadata_url' => 'wss://example.test/ws'],
    'broadcast' => $broadcast,
    'broadcast_data_url' => 'https://example.test/wp-json/zw/v1/broadcast_data',
    'schedule_refresh_after' => 30,
    'progress' => 50,
    'media_artwork' => [],
    'upcoming' => [$broadcast],
    'frequency_groups' => [
        [
            'badge' => 'FM',
            'title' => 'Via de ether',
            'unit' => 'FM',
            'channels' => [['value' => $text_payload, 'place' => $script_payload]],
        ],
    ],
];

// Cover both now-playing branches selected by has_stream.
$fm_page_html = [];
foreach (['stream' => [['url' => 'https://example.test/live.mp3', 'type' => 'audio/mpeg']], 'no stream' => []] as $label => $sources) {
    $fm_page_html[$label] = $twig->render('page-fm-player.twig', ['stream_sources' => $sources] + $fm_page_context);

    $check(
        sprintf('page-fm-player.twig (%s)', $label),
        $fm_page_html[$label],
        ['<img src=x', '<script>', '" onerror="', 'Titel &amp;amp; pagina'],
        ['&lt;img src=x', '&lt;script&gt;', 'Titel &amp; pagina']
    );
}

// setupVolume() expects all five controls when a stream exists.
$check_hooks(
    'page-fm-player.twig (volume)',
    $fm_page_html['stream'],
    ['data-volume-control', 'data-volume-toggle', 'data-volume-panel', 'data-volume', 'data-volume-value']
);

// The JSON-LD must stay one valid script element whatever the page values hold.
$tv_poster = 'https://example.test/p.jpg</script><script>alert(4)</script>';
$tv_stream = 'https://example.test/live.m3u8?a=1&b="2"';
$tv_page = new class ($tv_poster, $tv_stream) {
    public string $title = 'TV &#8220;Live&#8221; &amp; &quot;meer&quot;';
    public string $link = 'https://example.test/tv/';

    public function __construct(private string $poster, private string $stream)
    {
    }

    public function meta(string $key): ?string
    {
        return ['tv_webplayer_poster' => $this->poster, 'tv_webplayer_hls_stream' => $this->stream][$key] ?? null;
    }

    public function date(string $format): string
    {
        return '2026-11-30T12:00:00+01:00';
    }
};

$tv_head = $twig->load('page-tv-player.twig')->renderBlock('head', [
    'post' => $tv_page,
    'tv_today' => [['name' => 'Het "Nieuws"'], ['name' => 'Sport &amp; Zo'], ['name' => '</script>']],
]);
// The charset hint stops DOMDocument from reading the UTF-8 quotes as Latin-1.
$tv_scripts = $xpath_for('<meta charset="utf-8">' . $tv_head)->query('//script');
$tv_data = $tv_scripts->length === 1 ? json_decode($tv_scripts->item(0)->textContent, true) : null;
$tv_expected = [
    'name' => 'TV “Live” & "meer" - Live',
    'description' => 'TV “Live” & "meer" - Live televisie met vandaag Het "Nieuws", Sport & Zo en </script>',
    'thumbnailUrl' => $tv_poster,
    'contentUrl' => $tv_stream,
    'embedUrl' => 'https://example.test/tv/',
];

if ($tv_scripts->length !== 1) {
    $failures[] = sprintf('page-tv-player.twig (JSON-LD): expected 1 script element, got %d', $tv_scripts->length);
} elseif (!is_array($tv_data)) {
    $failures[] = 'page-tv-player.twig (JSON-LD): block is not valid JSON';
} elseif (array_intersect_key($tv_data, $tv_expected) !== $tv_expected) {
    $failures[] = 'page-tv-player.twig (JSON-LD): values do not round-trip: ' . json_encode(array_intersect_key($tv_data, $tv_expected), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

$tv_quiet_head = $twig->load('page-tv-player.twig')->renderBlock('head', [
    'post' => new class () {
        // Malformed UTF-8 must not leave an empty script body.
        public string $title = "TV\xC3";
        public string $link = 'https://example.test/tv/';

        public function meta(string $key): ?string
        {
            return null;
        }

        public function date(string $format): string
        {
            return '2026-11-30T12:00:00+01:00';
        }
    },
    'tv_today' => [],
]);
$tv_quiet_data = json_decode((string) $xpath_for('<meta charset="utf-8">' . $tv_quiet_head)->query('//script')->item(0)?->textContent, true);
if (
    !is_array($tv_quiet_data)
    || $tv_quiet_data['description'] !== "TV\u{FFFD} - Live televisie"
    || array_key_exists('thumbnailUrl', $tv_quiet_data)
    || array_key_exists('contentUrl', $tv_quiet_data)
) {
    $failures[] = 'page-tv-player.twig (JSON-LD without schedule or media): unexpected output ' . $tv_quiet_head;
}

if ($failures) {
    fwrite(STDERR, implode(PHP_EOL, $failures) . PHP_EOL);
    exit(1);
}

echo 'OK: template escaping holds for all payloads' . PHP_EOL;
