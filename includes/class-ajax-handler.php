<?php
class OBM_Ajax_Handler {
    private static $instance = null;
    public static function get_instance() {
        if (null === self::$instance) self::$instance = new self();
        return self::$instance;
    }
    private function __construct() {
        $actions = ['update_status', 'save_notes', 'assign_staff', 'set_duration', 'set_start_time', 'set_payment', 'set_requested_date', 'use_backup_date'];
        foreach ($actions as $a) {
            add_action("wp_ajax_obm_{$a}", [$this, $a]);
        }
    }
    private function verify() {
        check_ajax_referer('obm_nonce', 'nonce');
        if (!current_user_can('obm_manage_bookings')) wp_send_json_error('Unauthorized', 403);
    }

    /** Load a lead by POSTed lead_id or 404. */
    private function require_lead() {
        $id = isset($_POST['lead_id']) ? (int) $_POST['lead_id'] : 0;
        if ($id <= 0) wp_send_json_error('Missing lead_id', 400);
        $lead = OBM_DB::get_lead($id);
        if (!$lead) wp_send_json_error('Lead not found', 404);
        return $lead;
    }

    private static function valid_date($s) {
        if (!is_string($s) || $s === '') return false;
        $d = DateTime::createFromFormat('Y-m-d', $s);
        return $d && $d->format('Y-m-d') === $s;
    }
    private static function valid_time($s) {
        return is_string($s) && preg_match('/^([01]?\d|2[0-3]):[0-5]\d$/', $s);
    }
    private static function valid_payment_status($s) {
        return in_array($s, ['none', 'deposit', 'full', 'paid', 'refunded', 'failed'], true);
    }

    public function update_status() {
        $this->verify();
        $lead = $this->require_lead();
        $id = (int) $lead->id;
        $action = sanitize_text_field($_POST['status_action'] ?? '');
        $gcal = OBM_Google_Calendar::get_instance();
        switch ($action) {
            case 'book':
                if ($lead->status === 'booked') {
                    wp_send_json_success(['status' => 'booked', 'changed' => false]);
                }
                $start_time = (string) ($_POST['start_time'] ?? $lead->start_time);
                $staff_id = (int) ($_POST['staff_id'] ?? $lead->staff_id);
                $service_duration = (string) ($_POST['duration'] ?? $lead->service_duration);
                $payment_status = $_POST['payment'] ?? null;
                if (!self::valid_time($start_time)) wp_send_json_error('A start time (HH:MM) is required to book.', 400);
                if ($service_duration === '') wp_send_json_error('A duration is required to book.', 400);
                // Staff assignment is OPTIONAL. Many sites never populate the
                // staff table at all, and requiring it here made every booking
                // impossible for them. Reject only an unknown non-zero id.
                if ($staff_id !== 0 && !OBM_DB::get_staff_member($staff_id)) {
                    wp_send_json_error('That staff member no longer exists.', 400);
                }
                if (OBM_DB::is_date_blocked($lead->requested_date)) wp_send_json_error('That date is blocked.', 409);
                // Double-booking protection only applies to a real assigned
                // resource. "Unassigned" is not a resource, so treating it as one
                // would block legitimate concurrent bookings.
                if ($staff_id > 0 && !OBM_REST_API::slot_is_available($lead->requested_date, $start_time, $staff_id, $id)) {
                    wp_send_json_error('That staff member is already booked for this date and time.', 409);
                }
                $data = [
                    'status' => 'booked',
                    'service_duration' => sanitize_text_field($service_duration),
                    'staff_id' => $staff_id,
                    'start_time' => $start_time,
                ];
                if ($payment_status !== null) {
                    if (!self::valid_payment_status((string) $payment_status)) wp_send_json_error('Invalid payment status', 400);
                    $data['payment_status'] = (string) $payment_status;
                }
                $old_status = $lead->status;
                OBM_DB::update_lead($id, $data);
                $lead = OBM_DB::get_lead($id);
                if ($gcal->is_connected() && $lead->google_event_id) {
                    $staff = OBM_DB::get_staff_member($lead->staff_id);
                    $gcal->update_event_booked($lead->google_event_id, $lead, $staff);
                }
                do_action('obm_lead_status_changed', $id, $old_status, 'booked');
                wp_send_json_success(['status' => 'booked', 'changed' => true]);
                break;
            case 'decline':
                if ($lead->status === 'declined') {
                    wp_send_json_success(['status' => 'declined', 'changed' => false]);
                }
                $old_status = $lead->status;
                OBM_DB::update_lead($id, ['status' => 'declined']);
                if ($gcal->is_connected() && $lead->google_event_id) {
                    $gcal->delete_event($lead->google_event_id);
                    OBM_DB::update_lead($id, ['google_event_id' => '']);
                }
                do_action('obm_lead_status_changed', $id, $old_status, 'declined');
                wp_send_json_success(['status' => 'declined', 'changed' => true]);
                break;
            case 'complete':
                if ($lead->status === 'completed') {
                    wp_send_json_success(['status' => 'completed', 'changed' => false]);
                }
                if ($lead->status !== 'booked') {
                    wp_send_json_error('Only booked leads can be completed', 409);
                }
                $old_status = $lead->status;
                OBM_DB::update_lead($id, ['status' => 'completed']);
                if ($gcal->is_connected() && $lead->google_event_id) {
                    $gcal->update_event_completed($lead->google_event_id, $lead);
                }
                do_action('obm_lead_status_changed', $id, $old_status, 'completed');
                wp_send_json_success(['status' => 'completed', 'changed' => true]);
                break;
            default:
                wp_send_json_error('Unknown status action', 400);
        }
    }

    public function save_notes() {
        $this->verify();
        $lead = $this->require_lead();
        OBM_DB::update_lead((int) $lead->id, ['notes' => sanitize_textarea_field($_POST['notes'] ?? '')]);
        wp_send_json_success();
    }

    public function assign_staff() {
        $this->verify();
        $lead = $this->require_lead();
        $new_staff_id = (int) ($_POST['staff_id'] ?? 0);
        if ($new_staff_id !== 0 && !OBM_DB::get_staff_member($new_staff_id)) {
            wp_send_json_error('Unknown staff_id', 400);
        }
        OBM_DB::update_lead((int) $lead->id, ['staff_id' => $new_staff_id]);
        if ($lead->status === 'booked' && $new_staff_id > 0 && $new_staff_id != $lead->staff_id) {
            OBM_Admin_Staff::send_staff_assignment_email((int) $lead->id);
        }
        wp_send_json_success();
    }

    public function set_duration() {
        $this->verify();
        $lead = $this->require_lead();
        OBM_DB::update_lead((int) $lead->id, ['service_duration' => sanitize_text_field($_POST['duration'] ?? '')]);
        wp_send_json_success();
    }

    public function set_requested_date() {
        $this->verify();
        $lead = $this->require_lead();
        $date = (string) ($_POST['requested_date'] ?? '');
        if (!self::valid_date($date)) wp_send_json_error('requested_date must be YYYY-MM-DD', 400);
        OBM_DB::update_lead((int) $lead->id, ['requested_date' => $date]);
        $lead = OBM_DB::get_lead((int) $lead->id);
        $gcal = OBM_Google_Calendar::get_instance();
        if ($gcal->is_connected() && $lead->google_event_id && $lead->status === 'booked') {
            $staff = OBM_DB::get_staff_member($lead->staff_id);
            $gcal->update_event_booked($lead->google_event_id, $lead, $staff);
        }
        wp_send_json_success();
    }

    public function set_start_time() {
        $this->verify();
        $lead = $this->require_lead();
        $time = (string) ($_POST['start_time'] ?? '');
        if (!self::valid_time($time)) wp_send_json_error('start_time must be HH:MM (24-hour)', 400);
        OBM_DB::update_lead((int) $lead->id, ['start_time' => $time]);
        wp_send_json_success();
    }

    public function set_payment() {
        $this->verify();
        $lead = $this->require_lead();
        $ps = (string) ($_POST['payment_status'] ?? '');
        if (!self::valid_payment_status($ps)) wp_send_json_error('Invalid payment_status', 400);
        OBM_DB::update_lead((int) $lead->id, ['payment_status' => $ps]);
        wp_send_json_success();
    }

    public function use_backup_date() {
        $this->verify();
        $lead = $this->require_lead();
        if (empty($lead->backup_date)) wp_send_json_error('No backup date', 400);
        if (!in_array($lead->status, ['proposed', 'booked'], true)) {
            wp_send_json_error('Backup swap only allowed on proposed/booked leads', 409);
        }
        $id = (int) $lead->id;
        $old = $lead->requested_date;
        OBM_DB::update_lead($id, ['requested_date' => $lead->backup_date, 'backup_date' => $old]);
        $lead = OBM_DB::get_lead($id);
        $gcal = OBM_Google_Calendar::get_instance();
        if ($gcal->is_connected() && $lead->google_event_id && $lead->status === 'booked') {
            $staff = OBM_DB::get_staff_member($lead->staff_id);
            $gcal->update_event_booked($lead->google_event_id, $lead, $staff);
        }
        wp_send_json_success(['new_date' => $lead->requested_date]);
    }
}
