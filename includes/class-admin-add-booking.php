<?php
class OBM_Admin_Add_Booking {
    private static $instance = null;
    public static function get_instance() {
        if (null === self::$instance) self::$instance = new self();
        return self::$instance;
    }
    private function __construct() {
        add_action('admin_post_obm_add_booking', [$this, 'handle_add']);
    }
    public function handle_add() {
        check_admin_referer('obm_add_booking_action');
        if (!current_user_can('obm_manage_bookings')) wp_die('Unauthorized');

        $name = sanitize_text_field($_POST['name'] ?? '');
        $email = sanitize_email($_POST['email'] ?? '');
        $phone = sanitize_text_field($_POST['phone'] ?? '');
        $requested_date = sanitize_text_field($_POST['requested_date'] ?? '');
        $backup_date = sanitize_text_field($_POST['backup_date'] ?? '');
        $start_time = sanitize_text_field($_POST['start_time'] ?? '');
        $status = sanitize_text_field($_POST['status'] ?? 'proposed');
        $staff_id = intval($_POST['staff_id'] ?? 0);
        $service_duration = sanitize_text_field($_POST['service_duration'] ?? '');
        $payment_status = sanitize_text_field($_POST['payment_status'] ?? 'none');

        // Validate
        if ($name === '') { wp_redirect(admin_url('admin.php?page=obm-add-booking&msg=error&detail=name_required')); exit; }
        if ($email !== '' && !is_email($email)) { wp_redirect(admin_url('admin.php?page=obm-add-booking&msg=error&detail=bad_email')); exit; }
        $check_date = DateTime::createFromFormat('Y-m-d', $requested_date);
        if (!$check_date || $check_date->format('Y-m-d') !== $requested_date) {
            wp_redirect(admin_url('admin.php?page=obm-add-booking&msg=error&detail=bad_date')); exit;
        }
        if ($backup_date !== '') {
            $bd = DateTime::createFromFormat('Y-m-d', $backup_date);
            if (!$bd || $bd->format('Y-m-d') !== $backup_date) {
                wp_redirect(admin_url('admin.php?page=obm-add-booking&msg=error&detail=bad_backup_date')); exit;
            }
        }
        if ($start_time !== '' && !preg_match('/^([01]?\d|2[0-3]):[0-5]\d$/', $start_time)) {
            wp_redirect(admin_url('admin.php?page=obm-add-booking&msg=error&detail=bad_time')); exit;
        }
        if (!in_array($status, ['proposed', 'booked'], true)) {
            wp_redirect(admin_url('admin.php?page=obm-add-booking&msg=error&detail=bad_status')); exit;
        }
        if ($staff_id !== 0 && !OBM_DB::get_staff_member($staff_id)) {
            wp_redirect(admin_url('admin.php?page=obm-add-booking&msg=error&detail=bad_staff')); exit;
        }
        if ($status === 'booked') {
            if ($start_time === '' || $service_duration === '' || $staff_id === 0) {
                wp_redirect(admin_url('admin.php?page=obm-add-booking&msg=error&detail=booked_requires_fields')); exit;
            }
            if (OBM_DB::is_date_blocked($requested_date)) {
                wp_redirect(admin_url('admin.php?page=obm-add-booking&msg=error&detail=date_blocked')); exit;
            }
            if (!OBM_REST_API::slot_is_available($requested_date, $start_time, $staff_id)) {
                wp_redirect(admin_url('admin.php?page=obm-add-booking&msg=error&detail=slot_taken')); exit;
            }
        }
        if (!in_array($payment_status, ['none', 'deposit', 'full', 'paid', 'refunded', 'failed'], true)) {
            wp_redirect(admin_url('admin.php?page=obm-add-booking&msg=error&detail=bad_payment_status')); exit;
        }

        $data = [
            'name' => $name,
            'email' => $email,
            'phone' => $phone,
            'requested_date' => $requested_date,
            'backup_date' => $backup_date,
            'start_time' => $start_time,
            'guests' => intval($_POST['guests'] ?? 0),
            'guests_under_6' => intval($_POST['guests_under_6'] ?? 0),
            'status' => $status,
            'service_duration' => $service_duration,
            'payment_status' => $payment_status,
            'staff_id' => $staff_id,
            'message' => sanitize_textarea_field($_POST['message'] ?? ''),
            'notes' => sanitize_textarea_field($_POST['notes'] ?? ''),
        ];

        $lead_id = OBM_DB::insert_lead($data);
        if (!$lead_id) {
            wp_redirect(admin_url('admin.php?page=obm-add-booking&msg=error&detail=insert_failed'));
            exit;
        }

        $gcal = OBM_Google_Calendar::get_instance();
        if ($gcal->is_connected()) {
            $lead = OBM_DB::get_lead($lead_id);
            $event = $gcal->create_event($lead);
            if ($event && isset($event['id'])) {
                OBM_DB::update_lead($lead_id, ['google_event_id' => $event['id']]);
                // Re-fetch so the booked-event update sees the just-persisted event ID
                $lead = OBM_DB::get_lead($lead_id);
                if ($status === 'booked') {
                    $staff = $lead->staff_id ? OBM_DB::get_staff_member($lead->staff_id) : null;
                    $gcal->update_event_booked($event['id'], $lead, $staff);
                }
            }
        }
        if ($status === 'booked') {
            do_action('obm_lead_status_changed', $lead_id, 'proposed', 'booked');
        }
        wp_redirect(admin_url('admin.php?page=obm-dashboard&msg=booking_added'));
        exit;
    }
    public function render() {
        $staff_list = OBM_DB::get_staff();
        $staff_label = obm_get('staff_label', 'Staff');
        $durations = array_map('trim', explode(',', obm_get('duration_options', '1 Hour, 1.5 Hours, 2 Hours, 2.5 Hours, 3 Hours, 3.5 Hours, 4 Hours')));
        ?>
        <div class="wrap obm-wrap">
        <h1>Add Booking</h1>
        <?php if (isset($_GET['msg']) && $_GET['msg'] === 'error'): ?>
        <div class="notice notice-error"><p>Error adding booking.</p></div>
        <?php endif; ?>
        <form method="post" action="<?php echo admin_url('admin-post.php'); ?>">
        <input type="hidden" name="action" value="obm_add_booking">
        <?php wp_nonce_field('obm_add_booking_action'); ?>
        <table class="form-table">
        <tr><th>Name *</th><td><input type="text" name="name" class="regular-text" required></td></tr>
        <tr><th>Email</th><td><input type="email" name="email" class="regular-text"></td></tr>
        <tr><th>Phone</th><td><input type="text" name="phone" class="regular-text"></td></tr>
        <tr><th>Date *</th><td><input type="date" name="requested_date" required></td></tr>
        <tr><th>Backup Date</th><td><input type="date" name="backup_date"></td></tr>
        <tr><th>Start Time</th><td><input type="time" name="start_time"></td></tr>
        <tr><th>Guests</th><td><input type="number" name="guests" value="0" min="0"></td></tr>
        <tr><th>Under 6</th><td><input type="number" name="guests_under_6" value="0" min="0"></td></tr>
        <tr><th>Status</th><td><select name="status">
            <option value="proposed">Proposed</option>
            <option value="booked">Booked</option>
        </select></td></tr>
        <tr><th>Duration</th><td><select name="service_duration">
            <option value="">Select</option>
            <?php foreach ($durations as $d): ?>
            <option value="<?php echo esc_attr($d); ?>"><?php echo esc_html($d); ?></option>
            <?php endforeach; ?>
        </select></td></tr>
        <tr><th><?php echo esc_html($staff_label); ?></th><td><select name="staff_id">
            <option value="0">Unassigned</option>
            <?php foreach ($staff_list as $s): ?>
            <option value="<?php echo $s->id; ?>"><?php echo esc_html($s->name); ?></option>
            <?php endforeach; ?>
        </select></td></tr>
        <tr><th>Payment</th><td><select name="payment_status">
            <option value="none">None</option>
            <option value="deposit">Deposit</option>
            <option value="full">Full</option>
        </select></td></tr>
        <tr><th>Message</th><td><textarea name="message" rows="3" class="large-text"></textarea></td></tr>
        <tr><th>Notes</th><td><textarea name="notes" rows="3" class="large-text"></textarea></td></tr>
        </table>
        <p><input type="submit" class="button button-primary button-hero" value="Add Booking"></p>
        </form></div>
        <?php
    }
}
