<?php

$resolved = Streekomroep\TvGemistCache::getBlock($attributes['dedupe'], $attributes['count']);

zw_render_desking_block('blok_tv_gemist', [
    'heading' => $attributes['heading'],
    'videos' => $resolved['videos'],
    'shows' => $resolved['shows'],
]);
