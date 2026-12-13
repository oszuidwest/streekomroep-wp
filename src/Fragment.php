<?php

namespace Streekomroep;

use Timber\Timber;

class Fragment extends Post
{
    public const string TYPE_VIDEO = 'Video';
    public const string TYPE_AUDIO = 'Audio';

    /**
     * Renders the player and enqueues Video.js for it, so call it before wp_head.
     */
    public function getEmbed(?string $posterUrl = null)
    {
        $url = $this->meta('fragment_url', ['format_value' => false]);
        if (!$url) {
            return null;
        }

        $type = $this->meta('fragment_type');
        if ($type === self::TYPE_VIDEO) {
            $embed = VideoRenderer::renderFromUrl($url, $posterUrl);
            if ($embed) {
                zw_require_videojs();
            }
            return $embed ?: null;
        } elseif ($type === self::TYPE_AUDIO) {
            if (!$posterUrl && ($thumbnail = $this->thumbnail())) {
                $posterUrl = zw_imgproxy($thumbnail, 1280, 720);
            }
            zw_require_videojs(hls: false);
            return Timber::compile('partial/player-audio-fragment.twig', [
                'src' => $url,
                'poster_url' => $posterUrl,
            ]);
        }

        return null;
    }

    /**
     * Returns the playable media files, MP4 first for video.
     *
     * @return list<array{src: string, type: string}>
     */
    public function getSources(): array
    {
        $url = $this->meta('fragment_url', ['format_value' => false]);
        if (!$url) {
            return [];
        }

        $type = $this->meta('fragment_type');
        if ($type === self::TYPE_AUDIO) {
            return [['type' => 'audio/mpeg', 'src' => $url]];
        }

        $video = $type === self::TYPE_VIDEO ? VideoRenderer::resolveVideo($url) : null;
        return $video?->isAvailable() ? $video->getSources() : [];
    }
}
