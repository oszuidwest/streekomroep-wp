<?php

namespace Streekomroep;

/**
 * Yoast SEO integration for video content (fragments and TV episodes).
 */
class VideoSeo
{
    public const int OG_IMAGE_WIDTH = 1920;
    public const int OG_IMAGE_HEIGHT = 1080;
    public static function register(): void
    {
        add_filter('wpseo_schema_graph_pieces', [self::class, 'addFragmentSchema'], 11, 2);

        add_filter('wpseo_opengraph_type', function ($type) {
            if (is_singular('fragment')) {
                return 'video.episode';
            }
            return $type;
        });

        add_action('template_redirect', [self::class, 'overrideTvEpisodeSeo']);
        add_action('template_redirect', [self::class, 'overrideFragmentSeo']);
    }

    public static function addFragmentSchema(array $pieces, $context): array
    {
        if (is_singular('fragment')) {
            $type = get_field('fragment_type', false, false);
            if ($type === Fragment::TYPE_VIDEO) {
                $video = self::getFragmentVideoData($context->post->ID);
                $pieces[] = new VideoObject($video);
            }
        }

        return $pieces;
    }

    public static function getFragmentVideoData(int $id): VideoData
    {
        $fragment = get_post($id);
        $video = new VideoData();
        $video->duration = (int)get_field('fragment_duur', $id, false);
        $video->name = get_the_title($fragment);
        // Plain text for the JSON-LD: fragment content is HTML or block markup.
        $video->description = zw_plain_text(wp_strip_all_tags(get_the_content(null, false, $fragment), true));
        $video->uploadDate = get_the_date('c', $fragment);
        $video->thumbnailUrl = self::socialImageUrl(get_the_post_thumbnail_url($fragment, 'full'));

        $url = get_field('fragment_url', $id, false);
        if (is_string($url) && $url !== '') {
            $bunnyVideo = VideoRenderer::resolveVideo($url);
            if ($bunnyVideo) {
                $video->contentUrl = $bunnyVideo->getMP4Url();
            }
        }

        return $video;
    }

    public static function overrideTvEpisodeSeo(): void
    {
        if (is_admin() || !is_singular('tv') || !isset($_GET['v'])) {
            return;
        }

        $videoId = is_string($_GET['v']) ? sanitize_text_field(wp_unslash($_GET['v'])) : '';
        $video = VideoCollection::findVideo(get_the_ID(), $videoId);

        if (!$video) {
            return;
        }

        $canonical = fn ($url) => $url . '?v=' . $video->getId();

        $title = fn () => $video->getName();

        $description = fn () => $video->getDescription();

        self::replaceSocialImage($video->getThumbnail());

        add_filter('wpseo_title', $title);
        add_filter('wpseo_metadesc', $description);
        add_filter('wpseo_canonical', $canonical);

        add_filter('wpseo_opengraph_title', $title);
        add_filter('wpseo_opengraph_desc', $description);
        add_filter('wpseo_opengraph_type', fn () => 'video.episode');
        add_filter('wpseo_opengraph_url', $canonical);

        add_filter('wpseo_twitter_title', $title);
        add_filter('wpseo_twitter_description', $description);

        $broadcastDateIso = $video->getBroadcastDate()?->format('c');

        add_filter('wpseo_frontend_presenters', function ($presenters) use ($broadcastDateIso) {
            foreach ($presenters as $i => $presenter) {
                if (
                    $broadcastDateIso !== null
                    && $presenter instanceof \Yoast\WP\SEO\Presenters\Open_Graph\Article_Modified_Time_Presenter
                ) {
                    $presenters[$i] = new VideoModifiedTimePresenter($broadcastDateIso);
                } elseif (
                    $broadcastDateIso !== null
                    && $presenter instanceof \Yoast\WP\SEO\Presenters\Open_Graph\Article_Published_Time_Presenter
                ) {
                    unset($presenters[$i]);
                }
            }

            return $presenters;
        });
    }

    public static function overrideFragmentSeo(): void
    {
        if (is_admin() || !is_singular('fragment')) {
            return;
        }

        $socialImageUrl = self::replaceSocialImage(get_the_post_thumbnail_url(null, 'full'));
        if ($socialImageUrl !== null) {
            add_filter('wpseo_schema_webpage', function ($data) use ($socialImageUrl) {
                $data['thumbnailUrl'] = $socialImageUrl;
                return $data;
            });
        }
    }

    /**
     * Returns the source image through imgproxy at the social image size, or null when
     * there is no usable source.
     */
    private static function socialImageUrl(string|false|null $source): ?string
    {
        if (!$source) {
            return null;
        }

        $src = \zw_normalize_imgproxy_src($source);
        if ($src === null) {
            \zw_log_invalid_imgproxy_src($source, 'keeping default social images');
            return null;
        }

        return zw_imgproxy($src, self::OG_IMAGE_WIDTH, self::OG_IMAGE_HEIGHT);
    }

    /**
     * Replaces Yoast's Open Graph, Twitter and schema image with the source image through
     * imgproxy. Without a usable source Yoast keeps its default. Returns the new URL.
     */
    private static function replaceSocialImage(string|false|null $source): ?string
    {
        $url = self::socialImageUrl($source);
        if ($url === null) {
            return null;
        }

        $image = ['url' => $url, 'width' => self::OG_IMAGE_WIDTH, 'height' => self::OG_IMAGE_HEIGHT];
        add_action('wpseo_add_opengraph_images', fn ($images) => $images->add_image($image));
        add_filter('wpseo_twitter_image', fn () => $url);
        add_filter('wpseo_frontend_presentation', function ($presentation) {
            $presentation->model->open_graph_image_id = null;
            $presentation->model->open_graph_image_meta = null;
            $presentation->model->open_graph_image = null;
            return $presentation;
        });
        add_filter('wpseo_schema_imageobject', fn ($data) => ['url' => $url, 'contentUrl' => $url] + $image + $data);

        return $url;
    }
}
