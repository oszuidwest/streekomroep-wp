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
        // No dimensions are declared here, so the original serves when it was not resized.
        $thumbnail = get_the_post_thumbnail_url($fragment, 'full');
        $video->thumbnailUrl = self::socialImageUrl($thumbnail) ?? ($thumbnail ?: null);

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

        if ($url = self::socialImageUrl($video->getThumbnail())) {
            self::replaceSocialImage($url);
        }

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
        if (is_singular('fragment') && ($url = self::socialImageUrl(get_the_post_thumbnail_url(null, 'full')))) {
            self::replaceSocialImage($url);
            add_filter('wpseo_schema_webpage', fn ($data) => ['thumbnailUrl' => $url] + $data);
        }
    }

    /** The source image at the social image size, or null when it was not resized to that size. */
    private static function socialImageUrl(string|false|null $source): ?string
    {
        $url = $source ? zw_imgproxy($source, self::OG_IMAGE_WIDTH, self::OG_IMAGE_HEIGHT) : null;
        return $url && $url !== $source ? $url : null;
    }

    /** Replaces Yoast's Open Graph, Twitter and schema image; without a call Yoast keeps its default. */
    private static function replaceSocialImage(string $url): void
    {
        $image = ['url' => $url, 'width' => self::OG_IMAGE_WIDTH, 'height' => self::OG_IMAGE_HEIGHT];
        add_action('wpseo_add_opengraph_images', fn ($images) => $images->add_image($image));
        add_filter('wpseo_twitter_image', fn () => $url);
        add_filter('wpseo_frontend_presentation', function ($presentation) {
            $presentation->model->open_graph_image_id = null;
            $presentation->model->open_graph_image_meta = null;
            $presentation->model->open_graph_image = null;
            return $presentation;
        });
        add_filter('wpseo_schema_imageobject', fn ($data) => ['contentUrl' => $url] + $image + $data);
    }
}
