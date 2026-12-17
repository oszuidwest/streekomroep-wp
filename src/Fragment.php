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
        if ($url = $this->getAudioUrl()) {
            zw_require_videojs('audio');
            return Timber::compile('partial/player-audio-fragment.twig', [
                'src' => $url,
                'poster_url' => $posterUrl ?: VideoRenderer::posterUrl($this->thumbnail()),
            ]);
        }

        $video = $this->getVideo();
        if (!$video) {
            return null;
        }

        zw_require_videojs();
        return VideoRenderer::renderPlayer($video, $posterUrl);
    }

    /**
     * Returns the playable media files, MP4 first for video.
     *
     * @return list<array{src: string, type: string}>
     */
    public function getSources(): array
    {
        if ($url = $this->getAudioUrl()) {
            return [['type' => 'audio/mpeg', 'src' => $url]];
        }

        return $this->getVideo()?->getSources() ?? [];
    }

    public function getAudioUrl(): ?string
    {
        return $this->raw_meta('fragment_type') === self::TYPE_AUDIO ? ($this->raw_meta('fragment_url') ?: null) : null;
    }

    /** Returns the Bunny video once it is playable. Asks the Bunny API at most once per instance. */
    public function getVideo(): ?Video
    {
        $this->video ??= ($this->raw_meta('fragment_type') === self::TYPE_VIDEO ? VideoRenderer::resolveVideo((string) $this->raw_meta('fragment_url')) : null) ?? false;
        return $this->video && $this->video->isAvailable() ? $this->video : null;
    }
}
