<?php

$broadcasts = [];
foreach (Streekomroep\BroadcastSchedule::radioShows() as $show) {
    $day = $show->recordings()->current();
    // The show page hides the recordings behind the password.
    if ($day && $show->post_password === '') {
        $broadcasts[] = ['show' => $show] + $day;
    }
}
usort($broadcasts, fn ($lhs, $rhs) => end($rhs['times']) <=> end($lhs['times']));

zw_render_desking_block('blok_gemist', [
    'heading' => $attributes['heading'],
    'broadcasts' => array_slice($broadcasts, 0, $attributes['count']),
    'radio_shows' => array_slice($broadcasts, $attributes['count'], 4),
] + Streekomroep\TvGemistCache::getBlock($attributes['dedupe'], $attributes['count']));
