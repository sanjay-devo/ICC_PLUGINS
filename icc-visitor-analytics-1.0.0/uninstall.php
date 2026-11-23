<?php
if (!defined('WP_UNINSTALL_PLUGIN')) { exit; }
$settings = get_option('iccva_settings', array());
if (empty($settings['delete_on_uninstall'])) { return; }
global $wpdb;
$tables = array('iccva_visitors', 'iccva_sessions', 'iccva_pageviews', 'iccva_email_logs', 'iccva_report_logs');
foreach ($tables as $table) {
    $wpdb->query('DROP TABLE IF EXISTS ' . $wpdb->prefix . $table);
}
delete_option('iccva_settings');
delete_option('iccva_db_version');
wp_clear_scheduled_hook('iccva_daily_report_event');
