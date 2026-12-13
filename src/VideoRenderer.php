<?php

namespace Streekomroep;

class VideoRenderer
{
    /** Featured images are cropped to 16:9. Use height zero for a source-ratio poster. */
    public static function posterUrl($source, int $height = 720): ?string
    {
        return $source ? zw_imgproxy($source, 1280, $height) : null;
    }

    /**
     * Renders a Video.js player for the video's HLS playlist.
     *
     * The player wraps a native <video> with the MP4 that plays wherever Video.js does not run.
     * Feeds, the editor preview and REST clients get only that native player, because feed
     * readers drop unknown elements together with their content.
     *
     * @param Video       $video
     * @param string|null $posterUrl Optional poster override; falls back to the Video's thumbnail when empty.
     * @return string
     */
    public static function renderPlayer(Video $video, ?string $posterUrl = null): string
    {
        $posterUrl = esc_url($posterUrl ?: (string) self::posterUrl($video->getThumbnail(), 0));
        $player = sprintf(
            '<video slot="media" controls preload="none" playsinline poster="%s" src="%s" style="width: 100%%; height: 100%%;"></video>',
            $posterUrl,
            esc_url($video->getMP4Url() ?: $video->getPlaylistUrl())
        );

        // admin-ajax.php counts as admin, so is_admin() covers AJAX previews too.
        if (!is_feed() && !is_admin() && !wp_is_serving_rest_request()) {
            $duration = $video->getDuration();
            $player = sprintf(
                '<media-i18n><video-player poster="%s"><video-skin class="block size-full">'
                . '<hlsjs-video src="%s" playsinline>%s</hlsjs-video>%s</video-skin></video-player></media-i18n>',
                $posterUrl,
                esc_url($video->getPlaylistUrl()),
                $player,
                $duration ? '<span class="video-duration">' . Site::format_duration($duration) . '</span>' : ''
            );
        }

        return sprintf('<div class="not-prose" style="aspect-ratio: %f;">%s</div>', $video->getAspectRatio(), $player);
    }

    /**
     * Resolves a Bunny player URL to a Video object.
     */
    public static function resolveVideo(string $url): ?Video
    {
        $id = BunnyClient::parseUrl(trim($url));
        if (!$id) {
            return null;
        }

        $credentials = BunnyClient::getCredentials($id->libraryId);
        if (!$credentials) {
            return null;
        }

        $client = new BunnyClient($credentials);
        $rawVideo = $client->fetchVideo($id);
        if (!$rawVideo) {
            return null;
        }

        VideoCollection::preprocessOne($rawVideo);

        return new Video($credentials, $rawVideo);
    }

    /**
     * Fetches a Bunny video and renders its player.
     *
     * @param string      $url
     * @param string|null $posterUrl Optional poster override forwarded to renderPlayer().
     * @return string|false Player HTML or false if unavailable
     */
    public static function renderFromUrl(string $url, ?string $posterUrl = null): string|false
    {
        $video = self::resolveVideo($url);
        if (!$video || !$video->isAvailable()) {
            return false;
        }

        return self::renderPlayer($video, $posterUrl);
    }
}
