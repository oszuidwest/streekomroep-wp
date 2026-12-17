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
        $url = $this->getUrl();
        if (!$url) {
            return null;
        }

        $type = $this->getType();
        if ($type === self::TYPE_VIDEO) {
            $embed = VideoRenderer::renderFromUrl($url, $posterUrl);
            if ($embed) {
                zw_require_videojs();
                return $embed;
            }
        } elseif ($type === self::TYPE_AUDIO) {
            zw_require_videojs('audio');
            return Timber::compile('partial/player-audio-fragment.twig', [
                'src' => $url,
                'poster_url' => $posterUrl ?: VideoRenderer::posterUrl($this->thumbnail()),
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
        $url = $this->getUrl();
        if ($url && $this->getType() === self::TYPE_AUDIO) {
            return [['type' => 'audio/mpeg', 'src' => $url]];
        }

        return $this->getVideo()?->getSources() ?? [];
    }

    public function getType(): string
    {
        return (string) $this->raw_meta('fragment_type');
    }

    public function getUrl(): string
    {
        return (string) $this->raw_meta('fragment_url');
    }

    /** Returns the Bunny video of a video fragment once it plays, at the cost of a Bunny API call. */
    public function getVideo(): ?Video
    {
        $video = $this->getType() === self::TYPE_VIDEO ? VideoRenderer::resolveVideo($this->getUrl()) : null;
        return $video?->isAvailable() ? $video : null;
    }
}
