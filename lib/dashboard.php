<?php

// Hides At a Glance, Site Health Status, Quick Draft and WordPress Events and News. Activity stays.
function zw_dashboard_remove_core_widgets(): void
{
    remove_meta_box('dashboard_right_now', 'dashboard', 'normal');
    remove_meta_box('dashboard_site_health', 'dashboard', 'normal');
    remove_meta_box('dashboard_quick_press', 'dashboard', 'side');
    remove_meta_box('dashboard_primary', 'dashboard', 'side');
}

add_action('wp_dashboard_setup', 'zw_dashboard_remove_core_widgets');
