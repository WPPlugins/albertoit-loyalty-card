<?php
/**
 * Plugin Name: AlbertoIT Loyalty Card
 * Description: Loyalty card for WooCommerce: a personal QR code per customer, points for online orders and scanned in-person purchases, personal reward coupons.
 * Version: 0.3.2
 * Author: Alberto IT
 * Author URI: https://albertoit.de/
 * Text Domain: albertoit-loyalty-card
 * Requires at least: 6.5
 * Requires PHP: 8.1
 * Requires Plugins: woocommerce
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * WC tested up to: 11.3.2
 *
 * All awarding features (online points, staff crediting, coupons) are OFF by
 * default. The shop owner enables them in Alberto IT Loyalty > Settings after choosing
 * a points scheme.
 */

if (!defined('ABSPATH')) {
    exit;
}

if (in_array('ait-treuekarte/ait-treuekarte.php', (array) get_option('active_plugins', array()), true)) {
    add_action('admin_notices', static function () {
        echo '<div class="notice notice-warning"><p>' . esc_html__('Deactivate the earlier AIT Treuekarte test build before using Alberto IT Loyalty Card.', 'albertoit-loyalty-card') . '</p></div>';
    });
    return;
}

define('AITT_VERSION', '0.3.2');
define('AITT_PATH', plugin_dir_path(__FILE__));
define('AITT_URL', plugin_dir_url(__FILE__));
define('AITT_BASENAME', plugin_basename(__FILE__));

require_once AITT_PATH . 'includes/class-aitt-core.php';
require_once AITT_PATH . 'includes/class-aitt-privacy.php';
AITT_Privacy::register();
require_once AITT_PATH . 'includes/class-aitt-account.php';
require_once AITT_PATH . 'includes/class-aitt-scan.php';

if (is_admin()) {
    require_once AITT_PATH . 'includes/class-aitt-admin.php';
}

register_activation_hook(__FILE__, array('AITT_Core', 'activate'));
register_deactivation_hook(__FILE__, array('AITT_Core', 'deactivate'));

add_action('before_woocommerce_init', function () {
    if (class_exists('\\Automattic\\WooCommerce\\Utilities\\FeaturesUtil')) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
});

add_action('plugins_loaded', function () {
    if (!class_exists('WooCommerce')) {
        return;
    }
    AITT_Core::instance();
    AITT_Account::instance();
    AITT_Scan::instance();
    if (is_admin()) {
        AITT_Admin::instance();
    }
});

// Mark all card and scan responses private before rendering or redirecting.
add_action('template_redirect', static function () {
    if (!get_query_var('aitt_scan') && !(function_exists('is_account_page') && is_account_page() && is_wc_endpoint_url(AITT_Account::ENDPOINT))) {
        return;
    }
    if (!defined('DONOTCACHEPAGE')) {
        define('DONOTCACHEPAGE', true);
    }
    do_action('litespeed_control_set_nocache', 'Private loyalty card or scan route');
    nocache_headers();
    header('Referrer-Policy: no-referrer');
}, 1);
