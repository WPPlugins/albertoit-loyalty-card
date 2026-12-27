<?php
/**
 * Admin dashboard, ledger and settings.
 */

if (!defined('ABSPATH')) {
    exit;
}

class AITT_Admin {

    private static $instance = null;

    public static function instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_action('admin_menu', array($this, 'menu'));
        add_action('admin_init', array($this, 'register_settings'));
        add_action('admin_post_aitt_receipt_refund', array($this, 'refund_receipt'));

    }

    public function refund_receipt() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Not allowed.', 'albertoit-loyalty-card'), '', array('response' => 403));
        }
        check_admin_referer('aitt_receipt_refund');
        $receipt = is_string($_POST['receipt'] ?? null) ? strtoupper(sanitize_text_field(wp_unslash($_POST['receipt']))) : '';
        $amount = is_string($_POST['remaining'] ?? null) ? sanitize_text_field(wp_unslash($_POST['remaining'])) : '';
        $valid = preg_match('/^[0-9]{1,6}(?:[.,][0-9]{1,2})?$/D', $amount);
        $result = $valid && AITT_Core::reconcile_staff_purchase($receipt, AITT_Core::purchase_cents($amount));
        wp_safe_redirect(admin_url('admin.php?page=aitt-loyalty&receipt_adjusted=' . ($result ? 'yes' : 'no')));
        exit;
    }

    public function menu() {
        add_menu_page(
            'Alberto IT Loyalty Card for WooCommerce',
            'Alberto IT Loyalty',
            'manage_options',
            'aitt-loyalty',
            array($this, 'render'),
            'dashicons-awards',
            56
        );
    }

    public function register_settings() {
        register_setting('aitt_group', AITT_Core::OPTION, array($this, 'sanitize'));
    }

    public function sanitize($input) {
        $input = is_array($input) ? $input : array();
        $out = AITT_Core::defaults();
        foreach (array('card_enabled', 'points_online_enabled', 'staff_credit_enabled', 'coupons_enabled') as $key) {
            $out[$key] = !empty($input[$key]) ? 1 : 0;
        }
        $out['brand_color'] = sanitize_hex_color($input['brand_color'] ?? '') ?: '#844218';
        return $out;
    }

    public function render() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Not allowed.', 'albertoit-loyalty-card'));
        }
        $s = AITT_Core::settings();
        $tab = is_string($_GET['tab'] ?? null) ? sanitize_key(wp_unslash($_GET['tab'])) : 'dashboard';
        echo '<div class="wrap"><h1>Alberto IT Loyalty Card for WooCommerce</h1>';
        settings_errors();
        echo '<h2 class="nav-tab-wrapper">';
        foreach (array('dashboard' => __('Dashboard', 'albertoit-loyalty-card'), 'settings' => __('Settings', 'albertoit-loyalty-card')) as $key => $label) {
            $active = ($tab === $key) ? ' nav-tab-active' : '';
            echo '<a class="nav-tab' . esc_attr($active) . '" href="' . esc_url(admin_url('admin.php?page=aitt-loyalty&tab=' . $key)) . '">' . esc_html($label) . '</a>';
        }
        echo '</h2>';

        if ('dashboard' === $tab) {
            $this->render_dashboard();

        } else {
            $this->render_settings($s);
        }

        echo '</div>';
    }

    private function render_dashboard() {
        global $wpdb;
        $table = $wpdb->prefix . AITT_Core::TABLE;
        $totals = $wpdb->get_row("SELECT COUNT(DISTINCT user_id) AS customers, COALESCE(SUM(points),0) AS movement FROM {$table}", ARRAY_A);
        $recent = $wpdb->get_results("SELECT user_id, points, amount, source, order_id, note, created_at FROM {$table} ORDER BY id DESC LIMIT 20", ARRAY_A);

        echo '<div class="card" style="max-width:640px;padding:16px;">';
        echo '<h2>' . esc_html(__('Loyalty overview', 'albertoit-loyalty-card')) . '</h2>';
        echo '<p><strong>' . esc_html(isset($totals['customers']) ? $totals['customers'] : 0) . '</strong> customers with points activity &middot; ';
        echo '<strong>' . esc_html(isset($totals['movement']) ? $totals['movement'] : 0) . '</strong> total point movements</p>';
        echo '</div>';

        echo '<h2>' . esc_html(__('Refund a scanned purchase', 'albertoit-loyalty-card')) . '</h2>';
        if (is_string($_GET['receipt_adjusted'] ?? null)) {
            $result = sanitize_key(wp_unslash($_GET['receipt_adjusted']));
            echo '<p>' . (($result === 'yes') ? esc_html__('Receipt updated.', 'albertoit-loyalty-card') : esc_html__('No change. Check the receipt and remaining product amount.', 'albertoit-loyalty-card')) . '</p>';
        }
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('aitt_receipt_refund');
        echo '<input type="hidden" name="action" value="aitt_receipt_refund">';
        echo '<p><label>Receipt number <input type="text" name="receipt" required></label></p>';
        echo '<p><label>Product amount still paid in EUR (0 for a full refund) <input type="number" name="remaining" min="0" step="0.01" required></label></p>';
        submit_button(__('Update points for receipt', 'albertoit-loyalty-card'), 'secondary');
        echo '</form>';

        echo '<h2>' . esc_html(__('Recent activity', 'albertoit-loyalty-card')) . '</h2><table class="widefat striped" style="max-width:900px"><thead><tr>';
        foreach (array(__('Date', 'albertoit-loyalty-card'), __('Customer', 'albertoit-loyalty-card'), __('Points', 'albertoit-loyalty-card'), __('Amount', 'albertoit-loyalty-card'), __('Source', 'albertoit-loyalty-card'), __('Note', 'albertoit-loyalty-card')) as $h) {
            echo '<th>' . esc_html($h) . '</th>';
        }
        echo '</tr></thead><tbody>';
        if (empty($recent)) {
            echo '<tr><td colspan="6">' . esc_html(__('No points activity yet.', 'albertoit-loyalty-card')) . '</td></tr>';
        }
        foreach ((array) $recent as $row) {
            $u = get_userdata($row['user_id']);
            echo '<tr><td>' . esc_html($row['created_at']) . '</td>';
            echo '<td>' . esc_html($u ? $u->display_name : '#' . $row['user_id']) . '</td>';
            echo '<td>' . esc_html($row['points']) . '</td>';
            echo '<td>' . esc_html(null !== $row['amount'] ? number_format((float) $row['amount'], 2) : '') . '</td>';
            echo '<td>' . esc_html($row['source']) . '</td>';
            echo '<td>' . esc_html($row['note']) . '</td></tr>';
        }
        echo '</tbody></table>';
    }

    private function field_checkbox($key, $label, $s) {
        echo '<label><input type="checkbox" name="' . esc_attr(AITT_Core::OPTION) . '[' . esc_attr($key) . ']" value="1" ' . checked(!empty($s[$key]), true, false) . '> ' . esc_html($label) . '</label><br>';
    }

    private function field_text($key, $label, $s, $type = 'text', $step = '') {
        echo '<tr><th scope="row"><label>' . esc_html($label) . '</label></th><td>';
        echo '<input type="' . esc_attr($type) . '" name="' . esc_attr(AITT_Core::OPTION) . '[' . esc_attr($key) . ']" value="' . esc_attr($s[$key]) . '" class="regular-text"' . ($step ? ' step="' . esc_attr($step) . '"' : '') . '>';
        echo '</td></tr>';
    }

    private function render_settings($s) {
        echo '<form method="post" action="options.php">';
        settings_fields('aitt_group');

        echo '<h2>' . esc_html(__('Points scheme', 'albertoit-loyalty-card')) . '</h2><p>1 point per €1 of products paid. Shipping excluded. Every 100 points unlocks a personal €5 product discount, from a €20 product subtotal. No cash redemption.</p>';
        echo '<h2>' . esc_html(__('Features', 'albertoit-loyalty-card')) . '</h2><p>';
        $this->field_checkbox('card_enabled', __('Loyalty card tab in the customer account (QR code, balance, rewards)', 'albertoit-loyalty-card'), $s);
        $this->field_checkbox('points_online_enabled', __('Award points automatically when an online order is completed', 'albertoit-loyalty-card'), $s);
        $this->field_checkbox('staff_credit_enabled', __('Let staff credit points by scanning a customer QR code', 'albertoit-loyalty-card'), $s);
        $this->field_checkbox('coupons_enabled', __('Issue reward coupons automatically at the threshold', 'albertoit-loyalty-card'), $s);
        echo '</p>';

        echo '<h2>' . esc_html(__('Branding', 'albertoit-loyalty-card')) . '</h2><table class="form-table">';
        $this->field_text('brand_color', __('Card color (hex, e.g. #B45A1B)', 'albertoit-loyalty-card'), $s);
        echo '</table>';

        submit_button(__('Save settings', 'albertoit-loyalty-card'));
        echo '</form>';
    }

}
