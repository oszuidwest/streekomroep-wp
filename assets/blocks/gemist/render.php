<?php

$broadcasts = [];
foreach (Streekomroep\BroadcastSchedule::radioShows() as $show) {
    $days = $show->recordings();
    // The show page hides the recordings behind the password.
    if ($days && $show->post_password === '') {
        $broadcasts[] = ['show' => $show] + $days[0];
    }
}
usort($broadcasts, fn ($lhs, $rhs) => end($rhs['times']) <=> end($lhs['times']));

zw_render_desking_block('blok_gemist', [
    'heading' => $attributes['heading'],
    'broadcasts' => array_slice($broadcasts, 0, $attributes['count']),
    'radio_shows' => array_slice($broadcasts, $attributes['count'], 4),
] + Streekomroep\TvGemistCache::getBlock($attributes['dedupe'], $attributes['count']));
