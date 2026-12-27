<?php
/**
 * Staff scan flow. The customer's QR encodes https://<shop>/treue/s/<token>/.
 *
 * Privacy and authorization rules:
 * - Anonymous visitors see only a generic page ("this is a loyalty card,
 *   staff log in to credit points"). No name, balance, email or history.
 * - A logged-in customer sees the page only for their own card.
 * - Crediting points requires the manage_woocommerce capability (shop
 *   manager or admin) AND the staff_credit_enabled setting.
 */

if (!defined('ABSPATH')) {
    exit;
}

class AITT_Scan {

    private static $instance = null;

    public static function instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public static function add_rewrite() {
        add_rewrite_rule('^treue/s/([a-f0-9]{32})/?$', 'index.php?aitt_scan=$matches[1]', 'top');
        add_rewrite_tag('%aitt_scan%', '([a-f0-9]{32})');
    }

    private function __construct() {
        add_action('init', array(__CLASS__, 'add_rewrite'));
        add_filter('query_vars', function ($vars) {
            $vars[] = 'aitt_scan';
            return $vars;
        });
        add_action('template_redirect', array($this, 'handle'));
    }

    public function handle() {
        $token = get_query_var('aitt_scan');
        if (empty($token)) {
            return;
        }
        nocache_headers();
        $s = AITT_Core::settings();
        header('Referrer-Policy: no-referrer');
        if (empty($s['card_enabled'])) {
            status_header(404);
            exit;
        }
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        if (!is_user_logged_in() || !current_user_can('manage_woocommerce')) {
            if ($method === 'POST') {
                status_header(403);
                exit;
            }
            $body = '<p>' . esc_html(__('This is a shop loyalty card.', 'albertoit-loyalty-card')) . '</p>';
            if (!is_user_logged_in() && is_string($token) && preg_match('/^[a-f0-9]{32}$/D', $token)) {
                $body .= '<p><a class="aitt-btn" href="' . esc_url(wp_login_url(home_url('/treue/s/' . $token . '/'))) . '">' . esc_html(__('Log in', 'albertoit-loyalty-card')) . '</a></p>';
            }
            $this->page(__('Loyalty card', 'albertoit-loyalty-card'), $body);
            exit;
        }
        $user_id = AITT_Core::find_user_by_token($token);

        if (!$user_id) {
            status_header(404);
            $this->page(__('This loyalty card was not found.', 'albertoit-loyalty-card'), '');
            exit;
        }

        // POST: staff credits points.
        if ('POST' === $method) {
            $this->handle_credit($user_id, $s, $token);
            exit;
        }

        $this->staff_form($user_id, '', $s);
        exit;
    }

    private function handle_credit($user_id, $s, $token) {
        if (!is_user_logged_in() || !current_user_can('manage_woocommerce')) {
            status_header(403);
            $this->page(__('Loyalty card', 'albertoit-loyalty-card'), '<p>' . esc_html(__('You do not have access to this loyalty card.', 'albertoit-loyalty-card')) . '</p>');
            return;
        }
        if (empty($s['staff_credit_enabled'])) {
            $this->staff_form($user_id, __('Point crediting is currently disabled in the loyalty settings.', 'albertoit-loyalty-card'), $s);
            return;
        }
        if (!is_string($_POST['_aitt_nonce'] ?? null) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_aitt_nonce'])), 'aitt_credit_' . $user_id)) {
            $this->staff_form($user_id, __('Security check failed. Please try again.', 'albertoit-loyalty-card'), $s);
            return;
        }
        $raw_amount = $_POST['aitt_amount'] ?? '';
        $raw_receipt = $_POST['aitt_receipt'] ?? '';
        $cents = AITT_Core::purchase_cents(is_string($raw_amount) ? sanitize_text_field(wp_unslash($raw_amount)) : '');
        $receipt = is_string($raw_receipt) ? strtoupper(sanitize_text_field(wp_unslash($raw_receipt))) : '';
        if ($cents < 100 || !preg_match('/^[A-Z0-9-]{4,48}$/D', $receipt)) {
            $this->staff_form($user_id, __('Enter a valid product amount and receipt number.', 'albertoit-loyalty-card'), $s);
            return;
        }
        if (!AITT_Core::add_staff_purchase($user_id, $cents, $receipt, $token)) {
            $this->staff_form($user_id, __('No points added. Check whether this receipt is already recorded.', 'albertoit-loyalty-card'), $s);
            return;
        }
        $points = intdiv($cents, 100);
        $new_balance = AITT_Core::balance($user_id);
        $body  = '<p class="aitt-ok"><strong>' . esc_html($points) . '</strong> ' . esc_html(__('points were credited. New balance:', 'albertoit-loyalty-card')) . ' <strong>' . esc_html($new_balance) . '</strong></p>';
        $this->staff_form($user_id, $body, $s, true);
    }

    private function staff_form($user_id, $message, $s, $is_html_message = false) {
        $customer = get_userdata($user_id);
        $name = $customer ? trim($customer->first_name . ' ' . $customer->last_name) : '';
        if ('' === $name && $customer) {
            $name = $customer->display_name;
        }
        $balance = AITT_Core::balance($user_id);

        $body = '';
        if ($message) {
            $body .= $is_html_message ? $message : '<p class="aitt-err">' . esc_html($message) . '</p>';
        }
        $body .= '<p>' . esc_html(__('Customer', 'albertoit-loyalty-card')) . ': <strong>' . esc_html($name) . '</strong><br>';
        $body .= esc_html(__('Current balance', 'albertoit-loyalty-card')) . ': <strong>' . esc_html($balance) . '</strong> ' . esc_html(__('points', 'albertoit-loyalty-card')) . '</p>';

        if (!empty($s['staff_credit_enabled'])) {
            $body .= '<form method="post" class="aitt-form">';
            $body .= '<input type="hidden" name="_aitt_nonce" value="' . esc_attr(wp_create_nonce('aitt_credit_' . $user_id)) . '">';
            $body .= '<label>' . esc_html(__('Purchase amount in EUR', 'albertoit-loyalty-card')) . '<br>';
            $body .= '<input type="number" name="aitt_amount" min="1" step="0.01" inputmode="decimal" required autofocus></label><br>';
            $body .= '<label>' . esc_html(__('Receipt number (non-online purchase only)', 'albertoit-loyalty-card')) . '<br>';
            $body .= '<input type="text" name="aitt_receipt" minlength="4" maxlength="48" pattern="[A-Za-z0-9-]+" required></label><br>';
            $body .= '<button type="submit" class="aitt-btn">' . esc_html(__('Credit', 'albertoit-loyalty-card')) . '</button>';
            $body .= '</form>';
        }
        $this->page(__('Credit points', 'albertoit-loyalty-card'), $body);
    }

    /**
     * Minimal standalone page for the scan flow (staff phone, no theme needed).
     */
    private function page($title, $body_html) {
        wp_enqueue_style('aitt-scan', AITT_URL . 'assets/aitt-scan.css', array(), AITT_VERSION);
        wp_add_inline_style('aitt-scan', '.aitt-scan{--aitt-brand:' . AITT_Core::brand_color() . '}');
        $allowed_body = array(
            'p' => array('class' => true),
            'a' => array('class' => true, 'href' => true),
            'strong' => array(),
            'br' => array(),
            'form' => array('class' => true, 'method' => true),
            'label' => array(),
            'input' => array('type' => true, 'name' => true, 'value' => true, 'min' => true, 'step' => true,
                'inputmode' => true, 'required' => true, 'autofocus' => true, 'minlength' => true,
                'maxlength' => true, 'pattern' => true),
            'button' => array('class' => true, 'type' => true),
        );
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html><head><meta charset="utf-8">';
        echo '<meta name="viewport" content="width=device-width, initial-scale=1">';
        echo '<meta name="robots" content="noindex,nofollow">';
        echo '<title>' . esc_html($title) . '</title>';
        // This standalone response exits before the theme's wp_head runs.
        wp_print_styles(array('aitt-scan'));
        echo '</head><body class="aitt-scan">';
        echo '<div class="aitt-head"><h1>' . esc_html(get_bloginfo('name')) . ' · ' . esc_html(__('Loyalty card', 'albertoit-loyalty-card')) . '</h1></div>';
        echo '<div class="aitt-wrap"><div class="aitt-card-box">' . wp_kses($body_html, $allowed_body) . '</div>';
        echo '<p class="aitt-back"><a href="' . esc_url(home_url('/')) . '">' . esc_html(__('Back to shop', 'albertoit-loyalty-card')) . '</a></p>';
        echo '</div></body></html>';
    }
}
