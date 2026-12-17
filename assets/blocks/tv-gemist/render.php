<?php

$resolved = Streekomroep\TvGemistCache::getBlock((bool) $attributes['dedupe'], max(1, min(24, (int) $attributes['count'])));

zw_render_desking_block('blok_tv_gemist', [
    'heading' => $attributes['heading'],
    'videos' => $resolved['videos'],
    'shows' => $resolved['shows'],
]);
