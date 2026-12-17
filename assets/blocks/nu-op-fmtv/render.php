<?php

$schedule = new Streekomroep\BroadcastSchedule();

zw_render_desking_block('blok_nu_op_fmtv', [
    'fm' => $schedule->getCurrentRadioBroadcast(),
    'tv' => array_column($schedule->getToday()->television, 'name'),
    'links' => [
        'fm' => zw_get_page_by_template('wp-page-fm-player.php'),
        'tv' => zw_get_page_by_template('wp-page-tv-player.php'),
    ],
]);
