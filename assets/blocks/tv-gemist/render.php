<?php

zw_render_desking_block(
    'blok_tv_gemist',
    ['heading' => $attributes['heading']] + Streekomroep\TvGemistCache::getBlock($attributes['dedupe'], $attributes['count'])
);
