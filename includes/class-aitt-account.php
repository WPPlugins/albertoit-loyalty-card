<?php
/**
 * Customer-facing loyalty card in the WooCommerce account area:
 * balance, personal QR code, reward coupons, wallet save buttons, history.
 */

if (!defined('ABSPATH')) {
    exit;
}

class AITT_Account {

    const ENDPOINT = 'treuekarte';

    private static $instance = null;

    public static function instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public static function add_endpoint() {
        add_rewrite_endpoint(self::ENDPOINT, EP_ROOT | EP_PAGES);
    }

    private function __construct() {
        add_action('init', array(__CLASS__, 'add_endpoint'));
        add_filter('woocommerce_get_query_vars', static function ($vars) { $vars[self::ENDPOINT] = self::ENDPOINT; return $vars; });
        add_filter('woocommerce_account_menu_items', array($this, 'menu_item'));
        add_action('woocommerce_account_' . self::ENDPOINT . '_endpoint', array($this, 'render'));
        add_action('wp_enqueue_scripts', array($this, 'assets'));
        add_action('template_redirect', array($this, 'apply_reward'));
    }

    public function menu_item($items) {
        $s = AITT_Core::settings();
        if (empty($s['card_enabled'])) {
            return $items;
        }
        $new = array();
        foreach ($items as $key => $label) {
            $new[$key] = $label;
            if ('orders' === $key) {
                $new[self::ENDPOINT] = __('Loyalty card', 'albertoit-loyalty-card');
            }
        }
        if (!isset($new[self::ENDPOINT])) {
            $new[self::ENDPOINT] = __('Loyalty card', 'albertoit-loyalty-card');
        }
        return $new;
    }

    public function assets() {
        if (!function_exists('is_account_page') || !is_account_page() || empty(AITT_Core::settings()['card_enabled'])) {
            return;
        }
        wp_enqueue_style('aitt-card', AITT_URL . 'assets/aitt.css', array(), AITT_VERSION);
        wp_add_inline_style('aitt-card', '.aitt-card{--aitt-brand:' . AITT_Core::brand_color() . '}');
        wp_enqueue_script('aitt-qrcode', AITT_URL . 'assets/qrcode.js', array(), '1.5.2', true);
        wp_enqueue_script('aitt-account', AITT_URL . 'assets/aitt-account.js', array('aitt-qrcode'), AITT_VERSION, true);
    }

    public function render() {
        $s = AITT_Core::settings();
        $user_id = get_current_user_id();
        if ($user_id < 1 || empty($s['card_enabled'])) {
            return;
        }
        nocache_headers();
        $balance = AITT_Core::balance($user_id);
        $scan_url = AITT_Core::scan_url($user_id);
        if (!$scan_url) { return; }
        $code = strtoupper(substr(basename($scan_url), 0, 8));

        echo '<div class="aitt-card">';
        echo '<h2>' . esc_html(__('Your loyalty card', 'albertoit-loyalty-card')) . '</h2>';
        echo '<div class="aitt-balance"><span class="aitt-balance-num">' . esc_html(max(0, $balance)) . '</span> ' . esc_html(__('points', 'albertoit-loyalty-card')) . '</div>';
        echo '<div class="aitt-qr" id="aitt-qr" data-qr="' . esc_attr($scan_url) . '"></div>';
        echo '<p class="aitt-hint">' . esc_html(__('Show this QR code when you buy in person. Online orders in your account earn points automatically.', 'albertoit-loyalty-card')) . '</p>';
        echo '<p class="aitt-code">' . esc_html(__('Your card code', 'albertoit-loyalty-card')) . ': <strong>' . esc_html($code) . '</strong></p>';

        $this->render_coupons($user_id);
        echo '</div>';
        $this->render_history($user_id);
    }

    public function apply_reward() {
        if (!is_account_page() || !is_wc_endpoint_url(self::ENDPOINT) || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !isset($_POST['aitt_use_reward'])) {
            return;
        }
        if (!is_user_logged_in() || empty(AITT_Core::settings()['card_enabled']) || !WC()->cart) {
            wp_die('Not allowed.', '', array('response' => 403));
        }
        $code = is_string($_POST['aitt_use_reward']) ? wc_format_coupon_code(sanitize_text_field(wp_unslash($_POST['aitt_use_reward']))) : '';
        $nonce = is_string($_POST['_aitt_reward_nonce'] ?? null) ? sanitize_text_field(wp_unslash($_POST['_aitt_reward_nonce'])) : '';
        if (!$code || !wp_verify_nonce($nonce, 'aitt_use_reward_' . $code)) {
            wp_die('Invalid request.', '', array('response' => 403));
        }
        if (!in_array($code, AITT_Core::available_rewards(get_current_user_id()), true)) {
            wc_add_notice(__('This discount is no longer available.', 'albertoit-loyalty-card'), 'error');
        } elseif (WC()->cart->is_empty()) {
            wc_add_notice(__('Add at least €20 in products, then use your discount.', 'albertoit-loyalty-card'), 'notice');
            wp_safe_redirect(wc_get_page_permalink('shop'), 303);
            exit;
        } elseif (WC()->cart->has_discount($code) || WC()->cart->apply_coupon($code)) {
            wp_safe_redirect(wc_get_checkout_url(), 303);
            exit;
        }
        wp_safe_redirect(wc_get_account_endpoint_url(self::ENDPOINT), 303);
        exit;
    }

    private function render_coupons($user_id) {
        if (empty(AITT_Core::settings()['coupons_enabled'])) {
            return;
        }
        $codes = AITT_Core::available_rewards($user_id);
        echo '<section class="aitt-rewards"><h3>' . esc_html(__('Your rewards', 'albertoit-loyalty-card')) . '</h3>';
        echo '<p>' . esc_html(__('Every 100 points unlock €5 off products. €20 minimum product subtotal, excluding shipping. No cash payout.', 'albertoit-loyalty-card')) . '</p>';
        if (!$codes) {
            echo '<p>' . esc_html(__('No discount available right now.', 'albertoit-loyalty-card')) . '</p></section>';
            return;
        }
        foreach ($codes as $code) {
            echo '<form method="post" class="aitt-reward-form"><p><strong>' . esc_html(__('€5 product discount available', 'albertoit-loyalty-card')) . '</strong></p>';
            wp_nonce_field('aitt_use_reward_' . $code, '_aitt_reward_nonce', false);
            echo '<button type="submit" name="aitt_use_reward" value="' . esc_attr($code) . '">' . esc_html(__('Use discount', 'albertoit-loyalty-card')) . '</button></form>';
        }
        echo '</section>';
    }

    private function render_history($user_id) {
        $rows = AITT_Core::history($user_id, 10);
        echo '<div class="aitt-history"><h3>' . esc_html(__('Recent points', 'albertoit-loyalty-card')) . '</h3>';
        if (empty($rows)) {
            echo '<p>' . esc_html(__('No points yet. Points appear here after your first order.', 'albertoit-loyalty-card')) . '</p></div>';
            return;
        }
        echo '<ul>';
        foreach ($rows as $row) {
            $label = __('Adjustment', 'albertoit-loyalty-card');
            if ('order' === $row['source']) {
                $label = __('Online order', 'albertoit-loyalty-card');
            } elseif ('staff' === $row['source']) {
                $label = __('Purchase (scanned)', 'albertoit-loyalty-card');
            } elseif ('refund' === $row['source']) {
                $label = __('Refund adjustment', 'albertoit-loyalty-card');
            }
            $pts = (int) $row['points'];
            echo '<li><span class="aitt-h-date">' . esc_html(date_i18n(get_option('date_format'), strtotime($row['created_at']))) . '</span> ';
            echo esc_html($label) . ' <strong class="' . ($pts >= 0 ? 'aitt-plus' : 'aitt-minus') . '">' . esc_html(($pts >= 0 ? '+' : '') . $pts) . '</strong></li>';
        }
        echo '</ul></div>';
    }
}
