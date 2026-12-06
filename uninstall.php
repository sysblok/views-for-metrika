<?php
/**
 * Deleting the plugin removes everything it stored: options (the token too),
 * transients, the cron event and the views meta.
 */

defined('WP_UNINSTALL_PLUGIN') || exit;

global $wpdb;

foreach (array('views_for_metrika_settings', 'views_for_metrika_token', 'views_for_metrika_status', 'views_for_metrika_lock') as $option) {
    delete_option($option);
}

// Reports, counters, per-user codes and messages: all transients share the prefix
$like = $wpdb->esc_like('_transient_views_for_metrika_') . '%';
$like_timeout = $wpdb->esc_like('_transient_timeout_views_for_metrika_') . '%';
$names = $wpdb->get_col($wpdb->prepare("SELECT option_name FROM $wpdb->options WHERE option_name LIKE %s", $like));
foreach ($names as $name) {
    delete_transient(substr($name, strlen('_transient_')));
}
$wpdb->query($wpdb->prepare("DELETE FROM $wpdb->options WHERE option_name LIKE %s OR option_name LIKE %s", $like, $like_timeout));

wp_clear_scheduled_hook('views_for_metrika_sync');
delete_post_meta_by_key('_views_for_metrika');
