<?php

zw_render_desking_block('blok_tv_gemist', [
    'heading' => $attributes['heading'],
    'broadcasts' => Streekomroep\RadioGemist::latest($attributes['count']),
] + Streekomroep\TvGemistCache::getBlock($attributes['dedupe'], $attributes['count']));
