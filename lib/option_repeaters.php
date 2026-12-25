<?php

/**
 * ACF stores every subfield of every repeater row on a settings page as its own option, and reads them one query at a
 * time. Load the options of all rows of a repeater together, right before ACF needs them.
 */
function zw_prime_repeater_options($value, $post_id, array $field)
{
    // ACF passes the number of rows when it loads a repeater and the new rows when it saves one.
    $saving = is_array($value);
    $rows = $saving ? count($value) : (int) $value;
    if ($post_id !== 'options' || !$rows) {
        return $value;
    }

    $options = [];
    for ($i = 0; $i < $rows; $i++) {
        foreach ($field['sub_fields'] as $sub_field) {
            $options[] = $option = 'options_' . $field['name'] . '_' . $i . '_' . $sub_field['name'];
            // Only a save reads the field key that ACF stores next to each value.
            if ($saving) {
                $options[] = '_' . $option;
            }
        }
    }
    wp_prime_option_caches($options);

    return $value;
}

// ACF handles the rows at priority 10. Nested repeaters pass through the same filters.
add_filter('acf/load_value/type=repeater', 'zw_prime_repeater_options', 5, 3);
add_filter('acf/update_value/type=repeater', 'zw_prime_repeater_options', 5, 3);
