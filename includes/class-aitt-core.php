<?php
if (!defined('ABSPATH')) {
    exit;
}

class AITT_Core {

    const OPTION = 'aitt_settings';
    const TABLE = 'aitt_points_log';

    private static $instance = null;

    public static function instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public static function defaults() {
        return array(
            // Points scheme (confirmed 2026-12-14).
            // Feature switches.
            'card_enabled'           => 0,
            'points_online_enabled'  => 0,
            'staff_credit_enabled'   => 0,
            'coupons_enabled'        => 0,
            // Branding.
            'brand_color'            => '#844218',
        );
    }

    public static function brand_color() {
        $color = self::settings()['brand_color'];
        return sanitize_hex_color(is_string($color) ? $color : '') ?: self::defaults()['brand_color'];
    }

    public static function settings() {
        $saved = get_option(self::OPTION, array());
        if (!is_array($saved)) {
            $saved = array();
        }
        return wp_parse_args($saved, self::defaults());
    }

    public static function activate() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset_collate = $wpdb->get_charset_collate();
        $table = $wpdb->prefix . self::TABLE;
        $sql = "CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NOT NULL,
            points INT NOT NULL,
            amount DECIMAL(10,2) NULL,
            source VARCHAR(20) NOT NULL DEFAULT 'manual',
            order_id BIGINT UNSIGNED NULL,
            event_key VARCHAR(72) NOT NULL,
            note VARCHAR(255) NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY event_key (event_key),
            KEY user_id (user_id),
            KEY order_id (order_id)
        ) ENGINE=InnoDB {$charset_collate};";
        dbDelta($sql);
        add_option(self::OPTION, self::defaults());
        AITT_Scan::add_rewrite();
        AITT_Account::add_endpoint();
        flush_rewrite_rules();
    }

    public static function deactivate() {
        // Fail closed if validation is no longer registered after deactivation.
        $ids = get_posts(array('post_type' => 'shop_coupon', 'post_status' => 'publish',
            'meta_key' => '_aitt_owner', 'fields' => 'ids', 'numberposts' => -1));
        foreach ($ids as $id) {
            update_post_meta($id, '_aitt_paused_by_plugin', 1);
            wp_update_post(array('ID' => $id, 'post_status' => 'draft'));
        }
        delete_option('rewrite_rules');
    }

    private function __construct() {
        add_action('woocommerce_order_status_changed', array($this, 'sync_order'), 20, 1);
        add_action('woocommerce_delete_order', array($this, 'sync_order'), 20, 1);
        add_action('woocommerce_trash_order', array($this, 'sync_order'), 20, 1);
        add_action('woocommerce_untrash_order', array($this, 'sync_order'), 20, 1);
        add_action('woocommerce_order_refunded', array($this, 'sync_order'), 20, 1);
        add_action('woocommerce_refund_deleted', function ($refund_id, $order_id) { $this->sync_order($order_id); }, 20, 2);
        add_action('aitt_sync_retry', array($this, 'sync_order'));
        add_filter('woocommerce_coupon_is_valid', array($this, 'validate_reward'), 20, 2);
    }

    /* ------------------------------------------------------------------
     * Loyalty token and scan URL
     * ------------------------------------------------------------------ */

    private static function user_lock_key($id) {
        global $wpdb;
        return hash('sha256', $wpdb->prefix . 'aitt_user:' . (int) $id);
    }
    public static function lock_user($id) {
        global $wpdb;
        return '1' === (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 3)', self::user_lock_key($id)));
    }
    public static function unlock_user($id) {
        global $wpdb;
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', self::user_lock_key($id)));
    }

    public static function get_token($user_id) {
        if (!self::lock_user($user_id)) { return ''; }
        try {
        $token = get_user_meta($user_id, '_aitt_token', true);
        if (!is_string($token) || !preg_match('/^[a-f0-9]{32}$/', $token)) {
            $token = bin2hex(random_bytes(16));
            update_user_meta($user_id, '_aitt_token', $token);
        }
        return $token;
        } finally { self::unlock_user($user_id); }
    }

    public static function find_user_by_token($token) {
        if (!is_string($token) || !preg_match('/^[a-f0-9]{32}$/', $token)) {
            return 0;
        }
        $users = get_users(array(
            'meta_key'   => '_aitt_token',
            'meta_value' => $token,
            'number'     => 1,
            'fields'     => 'ID',
        ));
        return !empty($users) ? (int) $users[0] : 0;
    }

    public static function scan_url($user_id) {
        $token = self::get_token($user_id);
        return $token === '' ? '' : home_url('/treue/s/' . $token . '/', 'https');
    }

    /* ------------------------------------------------------------------
     * Balance and ledger
     * ------------------------------------------------------------------ */

    public static function balance($user_id) {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;
        return (int) $wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(points),0) FROM {$table} WHERE user_id = %d", $user_id));
    }

    public static function reconcile_staff_purchase($receipt, $cents) {
        global $wpdb;
        if (!current_user_can('manage_options') || $cents < 0 || !preg_match('/^[A-Z0-9-]{4,48}$/D', $receipt)) {
            return false;
        }
        $table = $wpdb->prefix . self::TABLE;
        $key = 'receipt:' . hash('sha256', $receipt);
        $amount = $cents / 100;
        $result = $wpdb->query($wpdb->prepare("UPDATE {$table} SET amount = %f, points = %d WHERE event_key = %s AND source = 'staff' AND amount > %f", $amount, intdiv($cents, 100), $key, $amount));
        return $result === 1;
    }

    public static function purchase_cents($amount) {
        if (!is_string($amount) || !preg_match('/^[0-9]{1,6}(?:[.,][0-9]{1,2})?$/D', $amount)) {
            return 0;
        }
        return self::cents(str_replace(',', '.', $amount));
    }

    public static function cents($amount) {
        return (int) round((float) $amount * 100);
    }

    public static function add_staff_purchase($user_id, $cents, $receipt, $token = null) {
        global $wpdb;
        if (!is_user_logged_in() || !current_user_can('manage_woocommerce') || get_woocommerce_currency() !== 'EUR' || empty(self::settings()['staff_credit_enabled'])) {
            return false;
        }
        if ($cents < 100 || !preg_match('/^[A-Z0-9-]{4,48}$/D', $receipt)) {
            return false;
        }
        if (!self::lock_user($user_id)) { return false; }
        try {
        if (!get_userdata($user_id) || ($token !== null && $token !== get_user_meta($user_id, '_aitt_token', true))) { return false; }
        $ok = $wpdb->insert($wpdb->prefix . self::TABLE, array(
            'user_id' => $user_id,
            'points' => intdiv($cents, 100),
            'amount' => $cents / 100,
            'source' => 'staff',
            'event_key' => 'receipt:' . hash('sha256', $receipt),
            'note' => 'Non-web receipt ' . $receipt . '; staff #' . get_current_user_id(),
            'created_at' => current_time('mysql'),
        ));
        return $ok === 1;
        } finally { self::unlock_user($user_id); }
    }

    public static function history($user_id, $limit = 10) {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;
        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT points, amount, source, order_id, note, created_at FROM {$table} WHERE user_id = %d ORDER BY id DESC LIMIT %d",
                $user_id,
                (int) $limit
            ),
            ARRAY_A
        );
    }

    /** Cents paid for line items, including their VAT and excluding shipping/fees. */
    public static function goods_cents($order, $kind) {
        $sum = 0;
        foreach ($order->get_items('line_item') as $item) {
            $sum += self::cents($kind === 'subtotal' ? $item->get_subtotal() : $item->get_total());
            $sum += self::cents($kind === 'subtotal' ? $item->get_subtotal_tax() : $item->get_total_tax());
        }
        return $sum;
    }

    public static function eligible_cents($order) {
        if ($order->get_currency() !== 'EUR' || !$order->has_status('completed')) {
            return 0;
        }
        $goods = self::goods_cents($order, 'total');
        foreach ($order->get_refunds() as $refund) {
            $refunded_goods = abs(self::goods_cents($refund, 'total'));
            $known = 0;
            foreach ($refund->get_items(array('line_item', 'shipping', 'fee')) as $item) {
                $known += self::cents($item->get_total()) + self::cents($item->get_total_tax());
            }
            // Unallocated partial refunds are conservatively counted against products.
            $goods -= $refunded_goods + max(0, self::cents($refund->get_amount()) - abs($known));
        }
        return max(0, $goods);
    }

    public function sync_order($order_id) {
        global $wpdb;
        $key = 'order:' . (int) $order_id;
        $table = $wpdb->prefix . self::TABLE;
        $lock = hash('sha256', $table . ':' . $order_id);
        if ('1' !== (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock))) {
            if (function_exists('as_schedule_single_action')) {
                as_schedule_single_action(time() + 60, 'aitt_sync_retry', array((int) $order_id), 'aitt', true);
            }
            return;
        }
        $locked_user = 0;
        try {
            $old = $wpdb->get_row($wpdb->prepare("SELECT user_id, points FROM {$table} WHERE event_key = %s", $key));
            if (!$old && empty(self::settings()['points_online_enabled'])) {
                return;
            }
            $order = wc_get_order($order_id);
            if (!$order instanceof WC_Order) {
                if ($old) { $wpdb->delete($table, array('event_key' => $key), array('%s')); }
                return;
            }
            if (!$old && (!$order->has_status('completed') || $order->get_customer_id() < 1 || !in_array($order->get_created_via(), array('checkout', 'store-api'), true))) {
                return;
            }
            $user = $old ? (int) $old->user_id : $order->get_customer_id();
            if (!self::lock_user($user)) {
                if (function_exists('as_schedule_single_action')) {
                    as_schedule_single_action(time() + 60, 'aitt_sync_retry', array((int) $order_id), 'aitt', true);
                }
                return;
            }
            $locked_user = $user;
            $created = $order->get_date_created();
            $reset = (int) get_user_meta($user, '_aitt_reset', true);
            if (!get_userdata($user) || ($reset && (!$created || $created->getTimestamp() <= $reset))) { return; }
            $amount = ((int) $order->get_customer_id() === (int) $user) ? self::eligible_cents($order) : 0;
            $points = intdiv($amount, 100);
            $result = $wpdb->query($wpdb->prepare("INSERT INTO {$table} (event_key,user_id,points,amount,source,order_id,created_at)
                VALUES (%s,%d,%d,%f,'order',%d,%s) ON DUPLICATE KEY UPDATE points=VALUES(points),amount=VALUES(amount)",
                $key, $user, $points, $amount / 100, $order_id, current_time('mysql')));
            if ($result === false && function_exists('as_schedule_single_action')) {
                as_schedule_single_action(time() + 60, 'aitt_sync_retry', array((int) $order_id), 'aitt', true);
            }
        } finally {
            if ($locked_user) { self::unlock_user($locked_user); }
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    /** Load stored WooCommerce coupons, including disabled and spent rewards. */
    private static function reward_coupons($user_id) {
        $groups = array();
        $posts = get_posts(array(
            'post_type' => 'shop_coupon',
            'post_status' => array_values(get_post_stati()),
            'meta_key' => '_aitt_owner',
            'meta_value' => $user_id,
            'numberposts' => -1,
            'orderby' => 'ID',
            'order' => 'ASC',
        ));
        foreach ($posts as $post) {
            $n = (int) get_post_meta($post->ID, '_aitt_reward_number', true);
            if ($n >= 1 && $n <= 100) {
                $groups[$n][] = $post;
            }
        }
        return $groups;
    }

    /** One existing coupon per threshold. A spent duplicate takes precedence. */
    private static function select_reward($posts, $reset) {
        $published = null;
        $paused = null;
        foreach ($posts as $post) {
            $epoch = get_post_meta($post->ID, '_aitt_reward_epoch', true);
            // Legacy coupons predate the epoch field. A coupon left over from
            // an unfinished erasure must not apply to points earned after it.
            if ('' !== $epoch ? (int) $epoch !== $reset : ($reset && (int) get_post_time('U', true, $post) < $reset)) {
                continue;
            }
            $coupon = new WC_Coupon($post->ID);
            if ($coupon->get_usage_count()) {
                return $coupon;
            }
            if ('publish' === $post->post_status && !$published) {
                $published = $coupon;
            } elseif ('draft' === $post->post_status && !$paused && get_post_meta($post->ID, '_aitt_paused_by_plugin', true)) {
                $paused = $coupon;
            }
        }
        return $published ?: $paused;
    }

    public static function available_rewards($user_id) {
        $available = array();
        if (empty(self::settings()['coupons_enabled']) || get_woocommerce_currency() !== 'EUR' || get_current_user_id() !== (int) $user_id || !class_exists('WC_Coupon')) {
            return $available;
        }
        if (!get_userdata($user_id) || self::balance($user_id) < 100 || !self::lock_user($user_id)) {
            return $available;
        }
        try {
            // The same per-customer lock covers issuance, balance updates and erasure.
            $count = intdiv(max(0, self::balance($user_id)), 100);
            $reset = (int) get_user_meta($user_id, '_aitt_reset', true);
            $groups = self::reward_coupons($user_id);
            for ($n = 1; $n <= min(100, $count); $n++) {
                if (isset($groups[$n])) {
                    $coupon = self::select_reward($groups[$n], $reset);
                } else {
                    // Generate once and store the code in WooCommerce. Identity
                    // is the customer and threshold, not an authentication salt.
                    $coupon = new WC_Coupon();
                    $coupon->set_code('ait-loyalty-' . bin2hex(random_bytes(16)));
                    $coupon->set_discount_type('fixed_cart');
                    $coupon->set_amount(5);
                    $coupon->set_usage_limit(1);
                    $coupon->set_individual_use(true);
                    $coupon->set_free_shipping(false);
                    $coupon->update_meta_data('_aitt_owner', $user_id);
                    $coupon->update_meta_data('_aitt_reward_number', $n);
                    $coupon->update_meta_data('_aitt_reward_epoch', $reset);
                    $coupon->save();
                    if (!$coupon->get_id()) {
                        break;
                    }
                }
                if (!$coupon || $coupon->get_usage_count()) {
                    continue;
                }
                $id = $coupon->get_id();
                if ('draft' === get_post_status($id) && get_post_meta($id, '_aitt_paused_by_plugin', true)) {
                    wp_update_post(array('ID' => $id, 'post_status' => 'publish'));
                    if ('publish' === get_post_status($id)) {
                        delete_post_meta($id, '_aitt_paused_by_plugin');
                    }
                }
                if ('publish' === get_post_status($id)) {
                    $available[] = $coupon->get_code();
                    break; // Offer one unused reward at a time.
                }
            }
        } finally {
            self::unlock_user($user_id);
        }
        return $available;
    }

    public function validate_reward($valid, $coupon) {
        $owner = (int) $coupon->get_meta('_aitt_owner');
        if (!$owner) {
            return $valid;
        }
        if (!$valid || empty(self::settings()['coupons_enabled']) || get_current_user_id() !== $owner || get_woocommerce_currency() !== 'EUR') {
            return false;
        }
        $n = (int) $coupon->get_meta('_aitt_reward_number');
        if ($n < 1 || self::balance($owner) < $n * 100 || !WC()->cart) {
            return false;
        }
        $groups = self::reward_coupons($owner);
        $reset = (int) get_user_meta($owner, '_aitt_reset', true);
        $selected = self::select_reward($groups[$n] ?? array(), $reset);
        if (!$selected || $selected->get_id() !== $coupon->get_id() || $selected->get_usage_count() || 'publish' !== get_post_status($coupon->get_id())) {
            return false;
        }
        // Cart product subtotal including its VAT, before coupons and excluding shipping and fees.
        $cart = WC()->cart;
        return self::cents($cart->get_subtotal()) + self::cents($cart->get_subtotal_tax()) >= 2000;
    }
}
