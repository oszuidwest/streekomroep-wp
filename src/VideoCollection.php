<?php

namespace Streekomroep;

use DateTime;
use League\CommonMark\Extension\FrontMatter\Data\SymfonyYamlFrontMatterParser;
use League\CommonMark\Extension\FrontMatter\Exception\InvalidFrontMatterException;
use League\CommonMark\Extension\FrontMatter\FrontMatterParser;

class VideoCollection
{
    private static ?FrontMatterParser $parser = null;

    private static function getParser(): FrontMatterParser
    {
        if (!self::$parser) {
            self::$parser = new FrontMatterParser(new SymfonyYamlFrontMatterParser());
        }
        return self::$parser;
    }

    /**
     * Pre-extracts broadcast data from one video's YAML front matter.
     * Sets _broadcastDate (ISO 8601 string or null), _broadcastTimestamp (int or null),
     * and _description on the object.
     */
    public static function preprocessOne(object $rawVideo): void
    {
        if (property_exists($rawVideo, '_broadcastTimestamp')) {
            return;
        }

        $rawVideo->_broadcastDate = null;
        $rawVideo->_broadcastTimestamp = null;
        $rawVideo->_description = '';

        $metaTags = is_array($rawVideo->metaTags ?? null) ? $rawVideo->metaTags : [];
        $description = array_find($metaTags, fn ($meta) => ($meta->property ?? null) === 'description')?->value;

        if (!$description) {
            return;
        }

        try {
            $result = self::getParser()->parse($description);
            $yaml = $result->getFrontMatter();
            $rawVideo->_description = $result->getContent();
        } catch (InvalidFrontMatterException) {
            $rawVideo->_description = $description;
            return;
        }

        if (!isset($yaml['broadcast_date'])) {
            return;
        }

        $broadcastDate = $yaml['broadcast_date'];
        if (is_int($broadcastDate)) {
            $broadcastDate = date('Y-m-d\TH:i:s', $broadcastDate);
        }

        try {
            $date = new DateTime($broadcastDate, wp_timezone());
            $rawVideo->_broadcastDate = $date->format('c');
            $rawVideo->_broadcastTimestamp = $date->getTimestamp();
        } catch (\Exception) {
            // Unparseable dates remain unavailable.
        }
    }

    /** What the theme reads. Bunny's other fields, such as view counts, would make an unchanged episode look changed. */
    private const array STORED_FIELDS = ['guid', 'title', 'status', 'length', 'width', 'height', 'availableResolutions', 'thumbnailFileName', '_broadcastDate', '_broadcastTimestamp', '_description'];

    /**
     * Pre-extracts broadcast dates and keeps only the stored fields, before cron saves the videos in post meta.
     */
    public static function preprocess(array $rawVideos): array
    {
        return array_map(function (object $rawVideo) {
            self::preprocessOne($rawVideo);
            return (object) array_intersect_key((array) $rawVideo, array_flip(self::STORED_FIELDS));
        }, $rawVideos);
    }

    /**
     * Returns available Video objects in reverse chronological order.
     */
    public static function sortAndFilter(BunnyCredentials $credentials, array $rawVideos): array
    {
        $nowTimestamp = time();

        // Skip malformed stored rows instead of failing the whole show.
        $filtered = array_filter($rawVideos, fn ($video) => is_object($video) && self::isAvailable($video, $nowTimestamp));

        usort($filtered, fn ($left, $right) => $right->_broadcastTimestamp <=> $left->_broadcastTimestamp);

        return array_map(fn ($raw) => new Video($credentials, $raw), $filtered);
    }

    /** Checks whether a finished episode has reached its broadcast date. */
    private static function isAvailable(object $rawVideo, int $nowTimestamp): bool
    {
        return $rawVideo->status === Video::STATUS_FINISHED
        && ($rawVideo->_broadcastTimestamp ?? null) !== null
        && $rawVideo->_broadcastTimestamp <= $nowTimestamp;
    }

    /** @var array<int, Video[]> */
    private static array $videos = [];

    /** Loads one available episode by GUID, picking the same duplicate as the sorted episode list. */
    public static function findVideo(int $postId, string $guid): ?Video
    {
        return array_find(self::forTvShow($postId), fn ($video) => $video->getId() === $guid);
    }

    /**
     * Loads and sorts TV episodes from post meta, cached for the current request.
     *
     * @return Video[]
     */
    public static function forTvShow(int $postId): array
    {
        $credentials = BunnyClient::getCredentials(ZW_BUNNY_LIBRARY_TV);
        if (!$credentials) {
            return [];
        }

        if (!array_key_exists($postId, self::$videos)) {
            $rawVideos = get_post_meta($postId, ZW_TV_META_VIDEOS, true);
            self::$videos[$postId] = self::sortAndFilter($credentials, is_array($rawVideos) ? $rawVideos : []);
        }

        return self::$videos[$postId];
    }
}
