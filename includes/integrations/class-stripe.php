<?php
class OBM_Integration_Stripe {
    private static $instance = null;
    public static function get_instance() {
        if (null === self::$instance) self::$instance = new self();
        return self::$instance;
    }

    private function __construct() {
        add_action('admin_menu', [$this, 'add_menu'], 99);
        add_action('admin_post_obm_stripe_settings', [$this, 'save_settings']);
        add_action('rest_api_init', [$this, 'register_webhook']);
        add_action('wp_ajax_obm_send_invoice', [$this, 'ajax_send_invoice']);
        add_action('wp_ajax_obm_process_refund', [$this, 'ajax_process_refund']);
    }

    private function get_secret_key() { return get_option('obm_stripe_secret_key', ''); }
    private function get_publishable_key() { return get_option('obm_stripe_publishable_key', ''); }
    private function get_webhook_secret() { return get_option('obm_stripe_webhook_secret', ''); }

    private function api($method, $endpoint, $body = []) {
        $url = 'https://api.stripe.com/v1/' . $endpoint;
        $args = [
            'method' => $method,
            'timeout' => 15,
            'headers' => [
                'Authorization' => 'Bearer ' . $this->get_secret_key(),
                'Content-Type' => 'application/x-www-form-urlencoded',
            ],
        ];
        if (!empty($body)) {
            $args['body'] = $body;
        }
        $response = wp_remote_request($url, $args);
        if (is_wp_error($response)) {
            error_log('OBM_Stripe: ' . $method . ' ' . $endpoint . ' wp_error: ' . $response->get_error_message());
            return false;
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code < 200 || $code >= 300) {
            error_log('OBM_Stripe: ' . $method . ' ' . $endpoint . ' HTTP ' . $code);
            return false;
        }
        return json_decode(wp_remote_retrieve_body($response), true);
    }

    public function create_payment_link($lead, $amount, $type = 'deposit') {
        $biz = obm_get('business_name', get_bloginfo('name'));

        $line_items = [];
        $item_idx = 0;

        // For balance invoices, show the deposit as a line item with 100% discount
        if ($type === 'balance') {
            $deposit_paid = $this->get_paid_amount($lead->id, 'deposit');
            if ($deposit_paid > 0) {
                $line_items["line_items[{$item_idx}][price_data][currency]"] = 'usd';
                $line_items["line_items[{$item_idx}][price_data][unit_amount]"] = 0;
                $line_items["line_items[{$item_idx}][price_data][product_data][name]"] = "Deposit Already Paid — \${$deposit_paid}";
                $line_items["line_items[{$item_idx}][quantity]"] = 1;
                $item_idx++;
            }
        }

        $desc = "{$biz} - " . ucfirst($type) . " for {$lead->name} on {$lead->requested_date}";
        $line_items["line_items[{$item_idx}][price_data][currency]"] = 'usd';
        $line_items["line_items[{$item_idx}][price_data][unit_amount]"] = intval(round($amount * 100));
        $line_items["line_items[{$item_idx}][price_data][product_data][name]"] = $desc;
        $line_items["line_items[{$item_idx}][quantity]"] = 1;

        $result = $this->api('POST', 'checkout/sessions', array_merge([
            'mode' => 'payment',
            'payment_method_types[0]' => 'card',
            'success_url' => home_url('/booking-app/?payment=success'),
            'cancel_url' => home_url('/booking-app/?payment=cancelled'),
            'customer_email' => $lead->email,
            'metadata[lead_id]' => $lead->id,
            'metadata[type]' => $type,
        ], $line_items));

        if ($result && isset($result['id'])) {
            global $wpdb;
            $wpdb->insert(OBM_DB::get_prefix() . 'payments', [
                'lead_id' => $lead->id,
                'type' => $type,
                'amount' => $amount,
                'stripe_id' => $result['id'],
                'status' => 'pending',
                'created_at' => current_time('mysql'),
            ]);
            return $result['url'] ?? false;
        }
        return false;
    }

    public function process_refund($lead_id, $payment_id = null) {
        global $wpdb;
        $p = OBM_DB::get_prefix();

        if ($payment_id) {
            $payment = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$p}payments WHERE id=%d", $payment_id));
        } else {
            $payment = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$p}payments WHERE lead_id=%d AND status='paid' AND refunded=0 ORDER BY id DESC LIMIT 1",
                $lead_id
            ));
        }

        if (!$payment || !$payment->stripe_id) return false;

        $session = $this->api('GET', 'checkout/sessions/' . $payment->stripe_id);
        if (!$session || empty($session['payment_intent'])) return false;

        $result = $this->api('POST', 'refunds', [
            'payment_intent' => $session['payment_intent'],
        ]);

        if ($result && isset($result['id'])) {
            $wpdb->update($p . 'payments', ['refunded' => 1, 'status' => 'refunded'], ['id' => $payment->id]);
            OBM_DB::update_lead($lead_id, ['payment_status' => 'refunded']);
            return true;
        }
        return false;
    }

    public function get_paid_amount($lead_id, $type = null) {
        global $wpdb;
        $p = OBM_DB::get_prefix();
        $sql = "SELECT COALESCE(SUM(amount),0) FROM {$p}payments WHERE lead_id=%d AND status='paid' AND refunded=0";
        if ($type) $sql .= $wpdb->prepare(" AND type=%s", $type);
        return floatval($wpdb->get_var($wpdb->prepare($sql, $lead_id)));
    }

    public function get_payments($lead_id) {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM " . OBM_DB::get_prefix() . "payments WHERE lead_id=%d ORDER BY created_at DESC",
            $lead_id
        ));
    }

    public function register_webhook() {
        register_rest_route('obm/v1', '/stripe-webhook', [
            'methods' => 'POST',
            'callback' => [$this, 'handle_webhook'],
            'permission_callback' => '__return_true',
        ]);
    }

    public function handle_webhook($request) {
        $payload = $request->get_body();
        $sig = $request->get_header('stripe-signature');
        $secret = $this->get_webhook_secret();

        // Webhook secret is mandatory — refuse if unconfigured
        if (empty($secret)) {
            return new WP_Error('webhook_unconfigured', 'Webhook secret not configured', ['status' => 503]);
        }
        if (empty($sig)) {
            return new WP_Error('missing_sig', 'Missing Stripe-Signature header', ['status' => 400]);
        }

        $elements = explode(',', $sig);
        $timestamp = '';
        $signatures = [];
        foreach ($elements as $el) {
            if (strpos($el, '=') === false) continue;
            list($key, $val) = explode('=', $el, 2);
            $key = trim($key);
            if ($key === 't') $timestamp = $val;
            if ($key === 'v1') $signatures[] = $val;
        }

        // Reject events with no timestamp or older than 5 minutes (replay protection)
        if (!$timestamp || abs(time() - (int) $timestamp) > 300) {
            return new WP_Error('stale_event', 'Event timestamp out of tolerance', ['status' => 400]);
        }

        $signed_payload = $timestamp . '.' . $payload;
        $expected = hash_hmac('sha256', $signed_payload, $secret);
        $match = false;
        foreach ($signatures as $candidate) {
            if (hash_equals($expected, $candidate)) { $match = true; break; }
        }
        if (!$match) {
            return new WP_Error('invalid_sig', 'Invalid signature', ['status' => 400]);
        }

        $event = json_decode($payload, true);
        if (!$event || empty($event['id']) || empty($event['type'])) {
            return new WP_Error('bad_json', 'Bad JSON', ['status' => 400]);
        }

        // Idempotency: short-circuit if this event was already processed
        $idempotency_key = 'obm_stripe_evt_' . md5($event['id']);
        if (get_transient($idempotency_key)) {
            return rest_ensure_response(['received' => true, 'duplicate' => true]);
        }
        // Record before processing so a crash mid-handler doesn't double-fire
        set_transient($idempotency_key, 1, 7 * DAY_IN_SECONDS);

        $this->dispatch_event($event);

        return rest_ensure_response(['received' => true]);
    }

    private function dispatch_event($event) {
        global $wpdb;
        $p = OBM_DB::get_prefix();
        $obj = $event['data']['object'] ?? [];

        switch ($event['type']) {
            case 'checkout.session.completed':
                $lead_id = (int) ($obj['metadata']['lead_id'] ?? 0);
                $type = $obj['metadata']['type'] ?? 'deposit';
                if (!$lead_id) return;
                // Only mark paid if currently pending (don't overwrite later refunded state)
                $wpdb->query($wpdb->prepare(
                    "UPDATE {$p}payments SET status='paid' WHERE stripe_id=%s AND status='pending'",
                    $obj['id']
                ));
                $new_status = ($type === 'full' || $type === 'balance') ? 'full' : 'deposit';
                OBM_DB::update_lead($lead_id, [
                    'payment_status' => $new_status,
                    'stripe_payment_intent' => $obj['payment_intent'] ?? '',
                ]);
                return;

            case 'checkout.session.expired':
            case 'checkout.session.async_payment_failed':
                if (!empty($obj['id'])) {
                    $wpdb->query($wpdb->prepare(
                        "UPDATE {$p}payments SET status='failed' WHERE stripe_id=%s AND status='pending'",
                        $obj['id']
                    ));
                }
                return;

            case 'charge.refunded':
            case 'charge.dispute.created':
                // Locate the payment via payment_intent
                $pi = $obj['payment_intent'] ?? '';
                if (!$pi) return;
                $lead_id = (int) $wpdb->get_var($wpdb->prepare(
                    "SELECT l.id FROM {$p}leads l WHERE l.stripe_payment_intent=%s LIMIT 1",
                    $pi
                ));
                if (!$lead_id) return;
                $wpdb->query($wpdb->prepare(
                    "UPDATE {$p}payments SET status='refunded', refunded=1 WHERE lead_id=%d AND status='paid'",
                    $lead_id
                ));
                OBM_DB::update_lead($lead_id, ['payment_status' => 'refunded']);
                return;

            case 'payment_intent.payment_failed':
                $pi = $obj['id'] ?? '';
                if (!$pi) return;
                $lead_id = (int) $wpdb->get_var($wpdb->prepare(
                    "SELECT l.id FROM {$p}leads l WHERE l.stripe_payment_intent=%s LIMIT 1",
                    $pi
                ));
                if ($lead_id) {
                    OBM_DB::update_lead($lead_id, ['payment_status' => 'failed']);
                }
                return;
        }
    }

    public function ajax_send_invoice() {
        check_ajax_referer('obm_nonce', 'nonce');
        if (!current_user_can('obm_manage_bookings')) wp_send_json_error('Unauthorized');

        $lead_id = intval($_POST['lead_id']);
        $amount = floatval($_POST['amount']);
        $type = sanitize_text_field($_POST['payment_type'] ?? 'deposit');
        $lead = OBM_DB::get_lead($lead_id);
        if (!$lead) wp_send_json_error('Lead not found');

        $url = $this->create_payment_link($lead, $amount, $type);
        if ($url) {
            $biz = obm_get('business_name', get_bloginfo('name'));
            $subj = "{$biz} - " . ucfirst($type) . " Payment";

            if ($type === 'balance') {
                $deposit_paid = $this->get_paid_amount($lead_id, 'deposit');
                $total = $deposit_paid + $amount;
                $body = "Hi {$lead->name},\n\n";
                $body .= "Here's a summary of your booking on {$lead->requested_date}:\n\n";
                $body .= "Total: \$" . number_format($total, 2) . "\n";
                $body .= "Deposit Paid: \$" . number_format($deposit_paid, 2) . "\n";
                $body .= "Balance Due: \$" . number_format($amount, 2) . "\n\n";
                $body .= "Please complete your remaining balance:\n\n{$url}\n\nThank you!\n{$biz}";
            } else {
                $body = "Hi {$lead->name},\n\nPlease complete your {$type} payment of \${$amount}:\n\n{$url}\n\nThank you!\n{$biz}";
            }

            wp_mail($lead->email, $subj, $body);

            if ($type === 'deposit') {
                OBM_DB::update_lead($lead_id, ['deposit_amount' => $amount]);
            } elseif ($type === 'balance') {
                $deposit_paid = $this->get_paid_amount($lead_id, 'deposit');
                OBM_DB::update_lead($lead_id, ['total_amount' => $deposit_paid + $amount]);
            } else {
                OBM_DB::update_lead($lead_id, ['total_amount' => $amount]);
            }

            wp_send_json_success(['payment_url' => $url]);
        } else {
            wp_send_json_error('Failed to create payment link');
        }
    }

    public function ajax_process_refund() {
        check_ajax_referer('obm_nonce', 'nonce');
        if (!current_user_can('obm_manage_bookings')) wp_send_json_error('Unauthorized');

        $lead_id = intval($_POST['lead_id']);
        if ($this->process_refund($lead_id)) {
            wp_send_json_success();
        } else {
            wp_send_json_error('Refund failed');
        }
    }

    public function add_menu() {
        // Settings rendered as tab under Settings page
    }

    public function save_settings() {
        check_admin_referer('obm_stripe_settings_action');
        if (!current_user_can('manage_options')) wp_die('Unauthorized');
        // Secret credentials are stored with autoload=false so they aren't loaded on every page
        update_option('obm_stripe_secret_key', sanitize_text_field($_POST['secret_key'] ?? ''), false);
        update_option('obm_stripe_publishable_key', sanitize_text_field($_POST['publishable_key'] ?? ''), false);
        update_option('obm_stripe_webhook_secret', sanitize_text_field($_POST['webhook_secret'] ?? ''), false);
        update_option('obm_stripe_deposit_amount', floatval($_POST['deposit_amount'] ?? 0));
        wp_redirect(admin_url('admin.php?page=obm-settings&tab=payments&msg=saved'));
        exit;
    }

    public function render_settings() {
        ?>
        <div>
        <?php if (isset($_GET['msg'])): ?>
        <div class="notice notice-success"><p>Settings saved.</p></div>
        <?php endif; ?>
        <form method="post" action="<?php echo admin_url('admin-post.php'); ?>">
            <input type="hidden" name="action" value="obm_stripe_settings">
            <?php wp_nonce_field('obm_stripe_settings_action'); ?>
            <table class="form-table">
            <tr><th>Publishable Key</th><td><input type="text" name="publishable_key" value="<?php echo esc_attr($this->get_publishable_key()); ?>" class="regular-text"></td></tr>
            <tr><th>Secret Key</th><td><input type="password" name="secret_key" value="<?php echo esc_attr($this->get_secret_key()); ?>" class="regular-text"></td></tr>
            <tr><th>Webhook Secret</th><td><input type="password" name="webhook_secret" value="<?php echo esc_attr($this->get_webhook_secret()); ?>" class="regular-text">
                <p class="description">Webhook URL: <code><?php echo rest_url('obm/v1/stripe-webhook'); ?></code></p></td></tr>
            <tr><th>Default Deposit Amount</th><td>$<input type="number" name="deposit_amount" value="<?php echo esc_attr(get_option('obm_stripe_deposit_amount', 50)); ?>" step="0.01" min="0" style="width:100px;"></td></tr>
            </table>
            <p><input type="submit" class="button button-primary" value="Save Stripe Settings"></p>
        </form>
        </div>
        <?php
    }
}
