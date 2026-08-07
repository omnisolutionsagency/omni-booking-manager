<?php
class OBM_REST_API {
    private static $instance = null;
    public static function get_instance() {
        if (null === self::$instance) self::$instance = new self();
        return self::$instance;
    }
    private function __construct() {
        add_action('rest_api_init', [$this, 'register_routes']);
    }

    public function check_permission() {
        return current_user_can('obm_manage_bookings');
    }

    // ---------- shared validation helpers ----------
    private static function valid_date($s) {
        if (!is_string($s) || $s === '') return false;
        $d = DateTime::createFromFormat('Y-m-d', $s);
        return $d && $d->format('Y-m-d') === $s;
    }
    private static function valid_time($s) {
        if (!is_string($s) || $s === '') return false;
        // Accept H:i or HH:MM (24-hour). Reject ambiguous AM/PM-free strings.
        return (bool) preg_match('/^([01]?\d|2[0-3]):[0-5]\d$/', $s);
    }
    private static function valid_status($s, array $allowed) {
        return is_string($s) && in_array($s, $allowed, true);
    }
    private static function valid_payment_status($s) {
        return self::valid_status($s, ['none', 'deposit', 'full', 'paid', 'refunded', 'failed']);
    }
    private static function valid_staff_id($id) {
        $id = (int) $id;
        if ($id === 0) return true; // 0 means unassigned
        return (bool) OBM_DB::get_staff_member($id);
    }
    /**
     * Returns true if (date, start_time, staff_id) is free for booking.
     * $ignore_lead_id lets us skip the current lead when re-booking it.
     */
    public static function slot_is_available($date, $start_time, $staff_id, $ignore_lead_id = 0) {
        global $wpdb;
        $t = OBM_DB::get_prefix() . 'leads';
        $sql = "SELECT id FROM $t WHERE status='booked' AND requested_date=%s AND start_time=%s AND staff_id=%d AND id <> %d LIMIT 1";
        $row = $wpdb->get_var($wpdb->prepare($sql, $date, $start_time, (int) $staff_id, (int) $ignore_lead_id));
        return empty($row);
    }

    public function register_routes() {
        $ns = 'obm/v1';
        $perm = ['permission_callback' => [$this, 'check_permission']];
        register_rest_route($ns, '/leads', array_merge(['methods' => 'GET', 'callback' => [$this, 'get_leads']], $perm));
        register_rest_route($ns, '/leads', array_merge(['methods' => 'POST', 'callback' => [$this, 'create_lead']], $perm));
        register_rest_route($ns, '/leads/(?P<id>\d+)', array_merge(['methods' => 'GET', 'callback' => [$this, 'get_lead']], $perm));
        register_rest_route($ns, '/leads/(?P<id>\d+)', array_merge(['methods' => 'PATCH', 'callback' => [$this, 'update_lead']], $perm));
        register_rest_route($ns, '/leads/(?P<id>\d+)/book', array_merge(['methods' => 'POST', 'callback' => [$this, 'book_lead']], $perm));
        register_rest_route($ns, '/leads/(?P<id>\d+)/decline', array_merge(['methods' => 'POST', 'callback' => [$this, 'decline_lead']], $perm));
        register_rest_route($ns, '/leads/(?P<id>\d+)/complete', array_merge(['methods' => 'POST', 'callback' => [$this, 'complete_lead']], $perm));
        register_rest_route($ns, '/leads/(?P<id>\d+)/use-backup', array_merge(['methods' => 'POST', 'callback' => [$this, 'use_backup']], $perm));
        register_rest_route($ns, '/staff', array_merge(['methods' => 'GET', 'callback' => [$this, 'get_staff']], $perm));
        register_rest_route($ns, '/calendar', array_merge(['methods' => 'GET', 'callback' => [$this, 'get_calendar']], $perm));
        register_rest_route($ns, '/stats', array_merge(['methods' => 'GET', 'callback' => [$this, 'get_stats']], $perm));
        register_rest_route($ns, '/config', array_merge(['methods' => 'GET', 'callback' => [$this, 'get_config']], $perm));
        // Integration actions
        register_rest_route($ns, '/leads/(?P<id>\d+)/send-waiver', array_merge(['methods' => 'POST', 'callback' => [$this, 'send_waiver']], $perm));
        register_rest_route($ns, '/leads/(?P<id>\d+)/send-email', array_merge(['methods' => 'POST', 'callback' => [$this, 'send_email']], $perm));
        register_rest_route($ns, '/leads/(?P<id>\d+)/send-sms', array_merge(['methods' => 'POST', 'callback' => [$this, 'send_sms']], $perm));
        register_rest_route($ns, '/leads/(?P<id>\d+)/send-invoice', array_merge(['methods' => 'POST', 'callback' => [$this, 'send_invoice']], $perm));
        register_rest_route($ns, '/leads/(?P<id>\d+)/send-portal', array_merge(['methods' => 'POST', 'callback' => [$this, 'send_portal']], $perm));
        register_rest_route($ns, '/leads/(?P<id>\d+)/send-review', array_merge(['methods' => 'POST', 'callback' => [$this, 'send_review']], $perm));
    }

    public function get_leads($req) {
        $args = [];
        if ($req->get_param('status')) $args['status'] = sanitize_text_field($req->get_param('status'));
        if ($req->get_param('month')) $args['month'] = sanitize_text_field($req->get_param('month'));

        // Search across name / email / phone.
        $search = $req->get_param('search');
        if ($search !== null && trim((string) $search) !== '') {
            $args['search'] = sanitize_text_field($search);
        }

        // Sort. Unknown keys fall through to the DB layer's default rather than
        // erroring, so an old client can't be broken by a renamed sort key.
        $orderby = (string) $req->get_param('orderby');
        if ($orderby === '') $orderby = 'date_of_entry';   // newest enquiry first
        $args['orderby'] = $orderby;
        $args['order'] = strtoupper((string) $req->get_param('order')) === 'ASC' ? 'ASC' : 'DESC';

        // Pagination — bounded so callers can't ask for the whole table.
        // Default is deliberately high: the app fetches the list in one call and
        // a low cap silently hides recent leads past the cut-off.
        $per_page = intval($req->get_param('per_page'));
        if ($per_page <= 0) $per_page = 500;
        $per_page = max(1, min(1000, $per_page));

        $page = intval($req->get_param('page'));
        if ($page < 1) $page = 1;

        $offset_param = $req->get_param('offset');
        if ($offset_param !== null && $offset_param !== '') {
            $offset = max(0, intval($offset_param));
        } else {
            $offset = ($page - 1) * $per_page;
        }

        $args['limit'] = $per_page;
        $args['offset'] = $offset;

        $total = OBM_DB::count_leads($args);
        $leads = OBM_DB::get_leads($args);
        $out = [];
        foreach ($leads as $l) {
            $s = $l->staff_id ? OBM_DB::get_staff_member($l->staff_id) : null;
            $r = (array) $l;
            $r['staff_name'] = $s ? $s->name : '';
            $out[] = $r;
        }
        // Expose totals so a client can tell "that's all of them" from
        // "the server truncated the list".
        $response = rest_ensure_response($out);
        $response->header('X-WP-Total', (int) $total);
        $response->header('X-WP-TotalPages', $per_page > 0 ? (int) ceil($total / $per_page) : 1);
        return $response;
    }

    /** Sort keys the client may offer, surfaced via /config. */
    public function get_sort_options() {
        return [
            ['key' => 'date_of_entry', 'label' => 'Date Received'],
            ['key' => 'booking_date',  'label' => 'Booking Date'],
            ['key' => 'name',          'label' => 'Name'],
        ];
    }

    public function create_lead($req) {
        $name = sanitize_text_field($req->get_param('name') ?? '');
        if (empty($name)) return new WP_Error('missing_name', 'Name is required', ['status' => 400]);

        $email = sanitize_email($req->get_param('email') ?? '');
        if ($email && !is_email($email)) {
            return new WP_Error('bad_email', 'Invalid email address', ['status' => 400]);
        }

        $requested_date = (string) ($req->get_param('requested_date') ?? '');
        if ($requested_date !== '' && !self::valid_date($requested_date)) {
            return new WP_Error('bad_date', 'requested_date must be YYYY-MM-DD', ['status' => 400]);
        }
        $backup_date = (string) ($req->get_param('backup_date') ?? '');
        if ($backup_date !== '' && !self::valid_date($backup_date)) {
            return new WP_Error('bad_date', 'backup_date must be YYYY-MM-DD', ['status' => 400]);
        }
        $start_time = (string) ($req->get_param('start_time') ?? '');
        if ($start_time !== '' && !self::valid_time($start_time)) {
            return new WP_Error('bad_time', 'start_time must be HH:MM (24-hour)', ['status' => 400]);
        }

        // Only `proposed` may be set on creation — booking transitions go through book_lead
        $status = (string) ($req->get_param('status') ?? 'proposed');
        if ($status !== 'proposed') {
            return new WP_Error('bad_status', 'New leads must start as proposed', ['status' => 400]);
        }

        $payment_status = (string) ($req->get_param('payment_status') ?? 'none');
        if (!self::valid_payment_status($payment_status)) {
            return new WP_Error('bad_payment_status', 'Invalid payment_status', ['status' => 400]);
        }

        $staff_id = (int) ($req->get_param('staff_id') ?? 0);
        if (!self::valid_staff_id($staff_id)) {
            return new WP_Error('bad_staff', 'Unknown staff_id', ['status' => 400]);
        }

        $data = [
            'name' => $name,
            'email' => $email,
            'phone' => sanitize_text_field($req->get_param('phone') ?? ''),
            'requested_date' => $requested_date,
            'backup_date' => $backup_date,
            'start_time' => $start_time,
            'guests' => intval($req->get_param('guests') ?? 0),
            'guests_under_6' => intval($req->get_param('guests_under_6') ?? 0),
            'message' => sanitize_textarea_field($req->get_param('message') ?? ''),
            'notes' => sanitize_textarea_field($req->get_param('notes') ?? ''),
            'status' => 'proposed',
            'service_duration' => sanitize_text_field($req->get_param('service_duration') ?? ''),
            'payment_status' => $payment_status,
            'staff_id' => $staff_id,
        ];
        $lead_id = OBM_DB::insert_lead($data);
        if (!$lead_id) return new WP_Error('insert_failed', 'Failed to create', ['status' => 500]);
        $lead = OBM_DB::get_lead($lead_id);
        $gcal = OBM_Google_Calendar::get_instance();
        if ($gcal->is_connected()) {
            $event = $gcal->create_event($lead);
            if ($event && isset($event['id'])) {
                OBM_DB::update_lead($lead_id, ['google_event_id' => $event['id']]);
            }
        }
        return rest_ensure_response(['id' => $lead_id, 'status' => 'created']);
    }

    public function get_lead($req) {
        $l = OBM_DB::get_lead($req['id']);
        if (!$l) return new WP_Error('not_found', 'Not found', ['status' => 404]);
        $r = (array) $l;
        $s = $l->staff_id ? OBM_DB::get_staff_member($l->staff_id) : null;
        $r['staff_name'] = $s ? $s->name : '';
        return rest_ensure_response($r);
    }

    public function update_lead($req) {
        $id = (int) $req['id'];
        $lead = OBM_DB::get_lead($id);
        if (!$lead) return new WP_Error('not_found', 'Lead not found', ['status' => 404]);
        $data = [];
        if (($v = $req->get_param('notes')) !== null) {
            $data['notes'] = sanitize_textarea_field($v);
        }
        if (($v = $req->get_param('requested_date')) !== null) {
            if ($v !== '' && !self::valid_date($v)) return new WP_Error('bad_date', 'requested_date must be YYYY-MM-DD', ['status' => 400]);
            $data['requested_date'] = (string) $v;
        }
        if (($v = $req->get_param('start_time')) !== null) {
            if ($v !== '' && !self::valid_time($v)) return new WP_Error('bad_time', 'start_time must be HH:MM (24-hour)', ['status' => 400]);
            $data['start_time'] = (string) $v;
        }
        if (($v = $req->get_param('service_duration')) !== null) {
            $data['service_duration'] = sanitize_text_field($v);
        }
        if (($v = $req->get_param('staff_id')) !== null) {
            $sid = (int) $v;
            if (!self::valid_staff_id($sid)) return new WP_Error('bad_staff', 'Unknown staff_id', ['status' => 400]);
            $data['staff_id'] = $sid;
        }
        if (($v = $req->get_param('payment_status')) !== null) {
            if (!self::valid_payment_status((string) $v)) return new WP_Error('bad_payment_status', 'Invalid payment_status', ['status' => 400]);
            $data['payment_status'] = (string) $v;
        }
        if (!empty($data)) OBM_DB::update_lead($id, $data);
        // Notify new staff if reassigned on a booked lead
        if (isset($data['staff_id']) && $lead->status === 'booked' && $data['staff_id'] > 0 && $data['staff_id'] != $lead->staff_id) {
            OBM_Admin_Staff::send_staff_assignment_email($id);
        }
        return $this->get_lead($req);
    }

    public function book_lead($req) {
        $id = (int) $req['id'];
        $lead = OBM_DB::get_lead($id);
        if (!$lead) return new WP_Error('not_found', 'Not found', ['status' => 404]);

        // Idempotent: re-booking an already-booked lead is a no-op (don't re-fire downstream)
        if ($lead->status === 'booked') {
            return rest_ensure_response(['status' => 'booked', 'changed' => false]);
        }

        // Merge incoming overrides with current lead values, then validate together
        $start_time = (string) ($req->get_param('start_time') ?? $lead->start_time);
        $staff_id = (int) ($req->get_param('staff_id') ?? $lead->staff_id);
        $service_duration = (string) ($req->get_param('service_duration') ?? $lead->service_duration);
        $requested_date = (string) $lead->requested_date;
        $payment_status = $req->get_param('payment_status');

        if ($requested_date === '' || !self::valid_date($requested_date)) {
            return new WP_Error('bad_date', 'Lead has no valid requested_date', ['status' => 400]);
        }
        if (!self::valid_time($start_time)) {
            return new WP_Error('missing_start_time', 'start_time (HH:MM) is required to book', ['status' => 400]);
        }
        if ($service_duration === '') {
            return new WP_Error('missing_duration', 'service_duration is required to book', ['status' => 400]);
        }
        // Staff assignment is OPTIONAL — a site may never populate the staff
        // table. Reject only an unknown non-zero id.
        if (!self::valid_staff_id($staff_id)) {
            return new WP_Error('bad_staff', 'That staff member no longer exists.', ['status' => 400]);
        }
        if (OBM_DB::is_date_blocked($requested_date)) {
            return new WP_Error('date_blocked', 'That date is blocked.', ['status' => 409]);
        }
        // Only a real assigned resource can be double-booked; "unassigned" is not one.
        if ($staff_id > 0 && !self::slot_is_available($requested_date, $start_time, $staff_id, $id)) {
            return new WP_Error('slot_taken', 'That staff member is already booked for this date and time.', ['status' => 409]);
        }

        $data = [
            'status' => 'booked',
            'start_time' => $start_time,
            'staff_id' => $staff_id,
            'service_duration' => $service_duration,
        ];
        if ($payment_status !== null) {
            if (!self::valid_payment_status((string) $payment_status)) {
                return new WP_Error('bad_payment_status', 'Invalid payment_status', ['status' => 400]);
            }
            $data['payment_status'] = (string) $payment_status;
        }

        $old_status = $lead->status;
        OBM_DB::update_lead($id, $data);
        $lead = OBM_DB::get_lead($id);
        $gcal = OBM_Google_Calendar::get_instance();
        $calendar_synced = true;
        if ($gcal->is_connected() && $lead->google_event_id) {
            $staff = $lead->staff_id ? OBM_DB::get_staff_member($lead->staff_id) : null;
            $r = $gcal->update_event_booked($lead->google_event_id, $lead, $staff);
            $calendar_synced = (bool) $r;
        }
        do_action('obm_lead_status_changed', $id, $old_status, 'booked');
        return rest_ensure_response(['status' => 'booked', 'changed' => true, 'calendar_synced' => $calendar_synced]);
    }

    public function decline_lead($req) {
        $id = (int) $req['id'];
        $lead = OBM_DB::get_lead($id);
        if (!$lead) return new WP_Error('not_found', 'Not found', ['status' => 404]);
        if ($lead->status === 'declined') {
            return rest_ensure_response(['status' => 'declined', 'changed' => false]);
        }
        $old_status = $lead->status;
        OBM_DB::update_lead($id, ['status' => 'declined']);
        $gcal = OBM_Google_Calendar::get_instance();
        if ($gcal->is_connected() && $lead->google_event_id) {
            $gcal->delete_event($lead->google_event_id);
            OBM_DB::update_lead($id, ['google_event_id' => '']);
        }
        do_action('obm_lead_status_changed', $id, $old_status, 'declined');
        return rest_ensure_response(['status' => 'declined', 'changed' => true]);
    }

    public function complete_lead($req) {
        $id = (int) $req['id'];
        $lead = OBM_DB::get_lead($id);
        if (!$lead) return new WP_Error('not_found', 'Not found', ['status' => 404]);
        // Only booked leads may be completed
        if ($lead->status === 'completed') {
            return rest_ensure_response(['status' => 'completed', 'changed' => false]);
        }
        if ($lead->status !== 'booked') {
            return new WP_Error('bad_transition', 'Only booked leads can be completed', ['status' => 409]);
        }
        $old_status = $lead->status;
        OBM_DB::update_lead($id, ['status' => 'completed']);
        $gcal = OBM_Google_Calendar::get_instance();
        if ($gcal->is_connected() && $lead->google_event_id) {
            $gcal->update_event_completed($lead->google_event_id, $lead);
        }
        do_action('obm_lead_status_changed', $id, $old_status, 'completed');
        return rest_ensure_response(['status' => 'completed', 'changed' => true]);
    }

    // Integration REST actions
    public function send_waiver($req) {
        if (!class_exists('OBM_Integration_Waivers')) return new WP_Error('inactive', 'Waivers not active', ['status' => 400]);
        $r = OBM_Integration_Waivers::get_instance()->send_waiver_email($req['id']);
        return $r ? rest_ensure_response(['sent' => true]) : new WP_Error('failed', 'Failed to send', ['status' => 500]);
    }

    public function send_email($req) {
        if (!class_exists('OBM_Integration_Emails')) return new WP_Error('inactive', 'Emails not active', ['status' => 400]);
        $lead = OBM_DB::get_lead($req['id']);
        if (!$lead) return new WP_Error('not_found', 'Lead not found', ['status' => 404]);
        $slug = sanitize_text_field($req->get_param('template'));
        if ($slug === '') return new WP_Error('bad_template', 'template is required', ['status' => 400]);
        $allowed = [];
        foreach (OBM_Integration_Emails::get_instance()->get_templates() as $t) {
            if (isset($t->slug)) $allowed[] = $t->slug;
        }
        if (!in_array($slug, $allowed, true)) {
            return new WP_Error('bad_template', 'Unknown template', ['status' => 400]);
        }
        $r = OBM_Integration_Emails::get_instance()->send_template($slug, $req['id']);
        return $r ? rest_ensure_response(['sent' => true]) : new WP_Error('failed', 'Failed to send', ['status' => 500]);
    }

    public function send_sms($req) {
        if (!class_exists('OBM_Integration_SMS')) return new WP_Error('inactive', 'SMS not active', ['status' => 400]);
        $lead = OBM_DB::get_lead($req['id']);
        if (!$lead) return new WP_Error('not_found', 'Lead not found', ['status' => 404]);
        if (empty($lead->phone)) return new WP_Error('no_phone', 'No phone', ['status' => 400]);
        $msg = sanitize_textarea_field($req->get_param('message'));
        if ($msg === '' || $msg === null) {
            return new WP_Error('empty_message', 'message is required', ['status' => 400]);
        }
        if (strlen($msg) > 1600) {
            return new WP_Error('message_too_long', 'message exceeds 1600 character limit', ['status' => 400]);
        }
        $r = OBM_Integration_SMS::get_instance()->send($lead->phone, $msg, $req['id']);
        return $r ? rest_ensure_response(['sent' => true]) : new WP_Error('failed', 'Failed to send', ['status' => 500]);
    }

    public function send_invoice($req) {
        if (!class_exists('OBM_Integration_Stripe')) return new WP_Error('inactive', 'Stripe not active', ['status' => 400]);
        $lead = OBM_DB::get_lead($req['id']);
        if (!$lead) return new WP_Error('not_found', 'Lead not found', ['status' => 404]);
        if (empty($lead->email)) return new WP_Error('no_email', 'No email on lead', ['status' => 400]);
        $amount = floatval($req->get_param('amount'));
        if ($amount <= 0) {
            return new WP_Error('bad_amount', 'amount must be greater than 0', ['status' => 400]);
        }
        $type = sanitize_text_field($req->get_param('type') ?: 'deposit');
        if (!in_array($type, ['deposit', 'balance', 'full'], true)) {
            return new WP_Error('bad_type', 'type must be one of deposit|balance|full', ['status' => 400]);
        }
        $url = OBM_Integration_Stripe::get_instance()->create_payment_link($lead, $amount, $type);
        if ($url) {
            $biz = obm_get('business_name', get_bloginfo('name'));
            wp_mail($lead->email, "{$biz} - " . ucfirst($type) . " Payment", "Hi {$lead->name},\n\nPlease complete your {$type} payment of \${$amount}:\n\n{$url}\n\nThank you!\n{$biz}");
            return rest_ensure_response(['sent' => true, 'url' => $url]);
        }
        return new WP_Error('failed', 'Failed to create payment link', ['status' => 500]);
    }

    public function send_portal($req) {
        if (!class_exists('OBM_Integration_Portal')) return new WP_Error('inactive', 'Portal not active', ['status' => 400]);
        $lead = OBM_DB::get_lead($req['id']);
        if (!$lead || empty($lead->email)) return new WP_Error('no_email', 'No email', ['status' => 400]);
        $token = $lead->portal_token;
        if (empty($token)) $token = OBM_Integration_Portal::get_instance()->generate_token($req['id']);
        $url = home_url('/my-booking/' . $token);
        $biz = obm_get('business_name', get_bloginfo('name'));
        wp_mail($lead->email, "{$biz} — Your Booking Details", "Hi {$lead->name},\n\nView your booking details here:\n\n{$url}\n\nThank you!\n{$biz}");
        return rest_ensure_response(['sent' => true, 'url' => $url]);
    }

    public function send_review($req) {
        if (!class_exists('OBM_Integration_Reviews')) return new WP_Error('inactive', 'Reviews not active', ['status' => 400]);
        $r = OBM_Integration_Reviews::get_instance()->send_review_request($req['id']);
        return $r ? rest_ensure_response(['sent' => true]) : new WP_Error('failed', 'Failed to send', ['status' => 500]);
    }

    public function use_backup($req) {
        $id = $req['id'];
        $lead = OBM_DB::get_lead($id);
        if (!$lead || empty($lead->backup_date)) return new WP_Error('no_backup', 'No backup date', ['status' => 400]);
        $old = $lead->requested_date;
        OBM_DB::update_lead($id, ['requested_date' => $lead->backup_date, 'backup_date' => $old]);
        $lead = OBM_DB::get_lead($id);
        $gcal = OBM_Google_Calendar::get_instance();
        if ($gcal->is_connected() && $lead->google_event_id && $lead->status === 'booked') {
            $staff = $lead->staff_id ? OBM_DB::get_staff_member($lead->staff_id) : null;
            $gcal->update_event_booked($lead->google_event_id, $lead, $staff);
        }
        return rest_ensure_response(['new_date' => $lead->requested_date]);
    }

    public function get_staff($req) {
        return rest_ensure_response(OBM_DB::get_staff());
    }

    public function get_calendar($req) {
        $month = $req->get_param('month') ?: date('Y-m');
        $start = $month . '-01';
        $end = date('Y-m-t', strtotime($start));
        return rest_ensure_response([
            'leads' => OBM_DB::get_leads_by_date_range($start, $end),
            'blocked' => OBM_DB::get_blocked_dates(),
            'month' => $month,
        ]);
    }

    public function get_stats($req) {
        $counts = OBM_DB::get_stats();
        return rest_ensure_response([
            'proposed' => isset($counts['proposed']) ? (int) $counts['proposed'] : 0,
            'booked' => isset($counts['booked']) ? (int) $counts['booked'] : 0,
            'declined' => isset($counts['declined']) ? (int) $counts['declined'] : 0,
            'completed' => isset($counts['completed']) ? (int) $counts['completed'] : 0,
        ]);
    }

    public function get_config($req) {
        $integrations = OBM_Integrations::get_instance();
        $active = [];
        foreach (['waivers', 'emails', 'stripe', 'sms', 'reviews', 'portal'] as $k) {
            $active[$k] = $integrations->is_active($k);
        }
        $email_templates = [];
        if ($active['emails'] && class_exists('OBM_Integration_Emails')) {
            foreach (OBM_Integration_Emails::get_instance()->get_templates() as $t) {
                if ($t->active) $email_templates[] = ['slug' => $t->slug, 'name' => $t->name];
            }
        }
        if ($active['reviews']) {
            $email_templates[] = ['slug' => 'review_request', 'name' => 'Review Request'];
        }
        return rest_ensure_response([
            'business_name' => obm_get('business_name', get_bloginfo('name')),
            'brand_color' => obm_get('brand_color', '#2c5f2d'),
            'staff_label' => obm_get('staff_label', 'Staff'),
            'duration_options' => array_map('trim', explode(',', obm_get('duration_options', ''))),
            'integrations' => $active,
            'email_templates' => $email_templates,
            'default_deposit' => floatval(get_option('obm_stripe_deposit_amount', 50)),
            'sort_options' => $this->get_sort_options(),
        ]);
    }
}
