<?php
/**
 * Plugin Name:       ICC Visitor Analytics
 * Plugin URI:        null
 * License:           ICC Proprietary License
 * Description:       Website visitor analytics dashboard with visitor sessions, page journeys, device insights and email reports.
 * Version:           1.0.0
 * Author:            India Cyber Cafe Pvt. Ltd.
 * Author URI:        https://indiacybercafe.com
 * Requires at least: 6.0
 * Requires PHP: 8.1
 * Text Domain:       icc-visitor-analytics
 */
if (!defined('ABSPATH')) { exit; }

define('ICCVA_VERSION', '1.0.0');
define('ICCVA_DB_VERSION', '1.0.7');
define('ICCVA_FILE', __FILE__);
define('ICCVA_DIR', plugin_dir_path(__FILE__));
define('ICCVA_URL', plugin_dir_url(__FILE__));

require_once ICCVA_DIR . 'icc-plugins-registry.php';
require_once ICCVA_DIR . 'includes/class-iccva-plugin.php';

register_activation_hook(__FILE__, array('ICCVA_Plugin', 'activate'));
register_deactivation_hook(__FILE__, array('ICCVA_Plugin', 'deactivate'));

add_action('plugins_loaded', static function () {
    ICCVA_Plugin::instance();
}, 10);
