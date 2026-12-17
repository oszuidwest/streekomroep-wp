<?php

namespace Streekomroep;

use Timber\Timber;

class Fragment extends Post
{
    public const string TYPE_VIDEO = 'Video';
    public const string TYPE_AUDIO = 'Audio';

    private Video|false|null $video = null;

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
            $video = $this->getVideo();
            if ($video) {
                zw_require_videojs();
                return VideoRenderer::renderPlayer($video, $posterUrl);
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

    /** Returns the Bunny video of a video fragment once it plays. The first call asks the Bunny API. */
    public function getVideo(): ?Video
    {
        $this->video ??= ($this->getType() === self::TYPE_VIDEO ? VideoRenderer::resolveVideo($this->getUrl()) : null) ?? false;
        return $this->video && $this->video->isAvailable() ? $this->video : null;
    }
}
