<?php

// Four more shows go under the cards, the same number as for TV.
$broadcasts = Streekomroep\RadioGemist::latest($attributes['count'] + 4);

zw_render_desking_block('blok_tv_gemist', [
    'heading' => $attributes['heading'],
    'broadcasts' => array_slice($broadcasts, 0, $attributes['count']),
    'radio_shows' => array_slice($broadcasts, $attributes['count']),
] + Streekomroep\TvGemistCache::getBlock($attributes['dedupe'], $attributes['count']));
