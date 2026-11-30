<?php

function zw_tinymce_paste_as_text(array $init): array
{
    $init['paste_as_text'] = true;

    return $init;
}

add_filter('tiny_mce_before_init', 'zw_tinymce_paste_as_text');

// Pasting starts as plain text, and the "Paste as text" button would let editors switch that off.
function zw_tinymce_remove_paste_text_button(array $buttons): array
{
    return array_values(array_diff($buttons, ['pastetext']));
}

add_filter('mce_buttons_2', 'zw_tinymce_remove_paste_text_button');
