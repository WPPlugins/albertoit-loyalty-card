<?php
if (!defined('ABSPATH')) { exit; }

final class AITT_Privacy {
    public static function register() {
        add_action('admin_init', array(__CLASS__, 'policy'));
        add_filter('wp_privacy_personal_data_exporters', static function ($items) {
            $items['alberto-it-loyalty-card'] = array('exporter_friendly_name' => __('Loyalty card', 'albertoit-loyalty-card'), 'callback' => array(__CLASS__, 'export'));
            return $items;
        });
        add_filter('wp_privacy_personal_data_erasers', static function ($items) {
            $items['alberto-it-loyalty-card'] = array('eraser_friendly_name' => __('Loyalty card', 'albertoit-loyalty-card'), 'callback' => array(__CLASS__, 'erase'));
            return $items;
        });
        if (!is_multisite()) {
            add_action('delete_user', static function ($id) { self::erase_user((int) $id, false); });
        }
    }
    public static function policy() {
        wp_add_privacy_policy_content(__('Alberto IT Loyalty Card', 'albertoit-loyalty-card'),
            '<p>' . esc_html(__('When the loyalty card is enabled, it links an opaque QR identifier, a points ledger and earned coupons to your shop account. It records eligible product purchase and refund values, dates and receipt or order references to calculate points and prevent duplicate credits. Loyalty data stays on the shop site; this plugin does not send it to external services.', 'albertoit-loyalty-card')) . '</p>' .
            '<p>' . esc_html(__('The shop can include loyalty data in a WordPress personal data export or erase loyalty points, the QR identifier and loyalty coupons, without deleting ordinary orders. For an account that remains open, the shop keeps a loyalty reset date to prevent older orders from recreating points.', 'albertoit-loyalty-card')) . '</p>');
    }
    public static function export($email, $page = 1) {
        $u = get_user_by('email', $email);
        if (!$u) { return array('data' => array(), 'done' => true); }
        global $wpdb;
        $page = max(1, (int) $page);
        $offset = ($page - 1) * 50;
        $items = array();
        if ($page === 1) {
            $info = array(array('name' => __('Points', 'albertoit-loyalty-card'), 'value' => (string) AITT_Core::balance($u->ID)));
            $reset = (int) get_user_meta($u->ID, '_aitt_reset', true);
            if ($reset) { $info[] = array('name' => __('Loyalty reset date (UTC)', 'albertoit-loyalty-card'), 'value' => gmdate('c', $reset)); }
            $items[] = self::item('summary', $info, 'account');
        }
        $ledger = $wpdb->prefix . AITT_Core::TABLE;
        $rows = $wpdb->get_results($wpdb->prepare("SELECT id,points,amount,source,order_id,created_at FROM {$ledger} WHERE user_id=%d ORDER BY id LIMIT 51 OFFSET %d", $u->ID, $offset), ARRAY_A);
        foreach (array_slice($rows, 0, 50) as $row) {
            $items[] = self::item('ledger-' . $row['id'], array(
                array('name'=>__('Points', 'albertoit-loyalty-card'),'value'=>(string)$row['points']),
                array('name'=>__('Product amount', 'albertoit-loyalty-card'),'value'=>(string)$row['amount']),
                array('name'=>__('Source', 'albertoit-loyalty-card'),'value'=>(string)$row['source']),
                array('name'=>__('Order ID', 'albertoit-loyalty-card'),'value'=>(string)$row['order_id']),
                array('name'=>__('Date', 'albertoit-loyalty-card'),'value'=>(string)$row['created_at']),
            ), 'ledger');
        }
        $coupons = self::coupons($u->ID, $offset, 51);
        foreach (array_slice($coupons, 0, 50) as $id) {
            $items[] = self::item('reward-' . $id, array(
                array('name'=>__('Reward number', 'albertoit-loyalty-card'),'value'=>(string)get_post_meta($id, '_aitt_reward_number', true)),
                array('name'=>__('State', 'albertoit-loyalty-card'),'value'=>(string)get_post_status($id)),
            ), 'rewards');
        }
        return array('data' => $items, 'done' => count($rows) <= 50 && count($coupons) <= 50);
    }
    private static function item($id, $data, $section) {
        return array('group_id' => 'alberto-it-loyalty', 'group_label' => __('Loyalty card', 'albertoit-loyalty-card'), 'item_id' => $section . '-' . $id, 'data' => $data);
    }
    private static function coupons($id, $offset, $limit) {
        return get_posts(array('post_type'=>'shop_coupon','post_status'=>array('publish','draft','pending','private','trash'),
            'meta_key'=>'_aitt_owner','meta_value'=>$id,'fields'=>'ids','numberposts'=>$limit,'offset'=>$offset,'orderby'=>'ID','order'=>'ASC'));
    }
    public static function erase($email, $page = 1) {
        $u = get_user_by('email', $email);
        return $u ? self::erase_user((int) $u->ID, true) : array('items_removed'=>false,'items_retained'=>false,'messages'=>array(),'done'=>true);
    }
    private static function erase_user($id, $keep_reset) {
        $result = array('items_removed'=>false,'items_retained'=>false,'messages'=>array(),'done'=>true);
        if (!AITT_Core::lock_user($id)) {
            $result['items_retained'] = true;
            $result['messages'][] = __('The loyalty account was busy. Please retry erasure.', 'albertoit-loyalty-card');
            return $result;
        }
        try {
            global $wpdb;
            if ($keep_reset) {
                $reset = time();
                update_user_meta($id, '_aitt_reset', $reset);
                if ((int) get_user_meta($id, '_aitt_reset', true) !== $reset) {
                    $result['items_retained'] = true;
                    $result['messages'][] = __('The loyalty reset date could not be saved. Please retry erasure.', 'albertoit-loyalty-card');
                    return $result;
                }
                $result['items_retained'] = true;
                $result['messages'][] = __('A loyalty reset date remains on the account to prevent older orders from recreating points. Shop orders were not changed.', 'albertoit-loyalty-card');
            }
            $ids = self::coupons($id, 0, $keep_reset ? 51 : -1);
            $removed = $wpdb->delete($wpdb->prefix . AITT_Core::TABLE, array('user_id'=>$id), array('%d'));
            $deleted_token = delete_user_meta($id, '_aitt_token');
            $result['items_removed'] = $removed > 0 || $deleted_token;
            $failed = $removed === false || (bool) get_user_meta($id, '_aitt_token', true);
            foreach (($keep_reset ? array_slice($ids, 0, 50) : $ids) as $coupon) {
                if (wp_delete_post($coupon, true)) { $result['items_removed'] = true; } else { $failed = true; }
            }
            $result['done'] = !$keep_reset || $failed || count($ids) <= 50;
            if ($failed) {
                $result['items_retained'] = true;
                $result['messages'][] = __('Some loyalty data could not be removed. Please retry erasure.', 'albertoit-loyalty-card');
            }
            return $result;
        } finally { AITT_Core::unlock_user($id); }
    }
}
