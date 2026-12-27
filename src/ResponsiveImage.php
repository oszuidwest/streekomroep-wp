<?php

namespace Streekomroep;

final class ResponsiveImage
{
    /**
     * Builds imgproxy candidates at explicit widths and an aspect ratio.
     *
     * @param \Timber\ImageInterface|string|null $src Image source accepted by zw_imgproxy().
     * @param int[]|null                         $widths Candidate widths. Without them: half (at least 192), one and two times the width.
     * @param int                                $width Source width for the aspect ratio.
     * @param int                                $height Source height for the aspect ratio.
     */
    public static function srcsetForWidths($src, ?array $widths, int $width, int $height): string
    {
        if ($width <= 0 || $height <= 0) {
            return '';
        }

        $widths = array_unique($widths ?: [max(192, (int) round($width / 2)), $width, $width * 2]);
        sort($widths);

        $srcset = [];
        foreach ($widths as $srcsetWidth) {
            $srcsetHeight = self::scaleHeight($srcsetWidth, $width, $height);
            $srcset[] = \zw_imgproxy($src, $srcsetWidth, $srcsetHeight) . ' ' . $srcsetWidth . 'w';
        }

        return implode(', ', $srcset);
    }

    /**
     * Scales a height to the target width.
     *
     * Use with srcsetForWidths() to keep shared imgproxy URLs identical.
     */
    public static function scaleHeight(int $targetWidth, int $width, int $height): int
    {
        return (int) round($targetWidth / $width * $height);
    }
}
