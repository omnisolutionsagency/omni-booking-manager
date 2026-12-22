<?php
class OBM_Form_Handler {
    private static $instance = null;
    public static function get_instance() {
        if (null === self::$instance) self::$instance = new self();
        return self::$instance;
    }
    private function __construct() {
        add_action('elementor_pro/forms/new_record', [$this, 'handle_submission'], 10, 2);
    }

    public function handle_submission($record, $handler) {
        if (!obm_is_setup_complete()) return;

        // Only capture forms when an explicit form is configured (avoids hijacking unrelated forms)
        $form_id = (string) obm_get('elementor_form_id', '');
        if ($form_id === '') return;
        $form_meta = $record->get_form_settings('id');
        if ($form_meta !== $form_id) return;

        $fields = $record->get('fields');
        // Prefer field IDs over titles when building the lookup map (titles can collide / overwrite)
        $map_by_id = [];
        $map_by_title = [];
        foreach ($fields as $field) {
            if (!empty($field['id'])) $map_by_id[strtolower($field['id'])] = $field['value'];
            if (!empty($field['title'])) $map_by_title[strtolower(str_replace(' ', '_', $field['title']))] = $field['value'];
        }
        $lookup = function ($key) use ($map_by_id, $map_by_title) {
            $k = strtolower((string) $key);
            return $map_by_id[$k] ?? $map_by_title[$k] ?? '';
        };

        $field_map = obm_get('field_mapping', []);
        $name = sanitize_text_field($lookup($field_map['name'] ?? 'name'));
        $email = sanitize_email($lookup($field_map['email'] ?? 'email'));
        $phone = sanitize_text_field($lookup($field_map['phone'] ?? 'phone'));
        $requested_date = sanitize_text_field($lookup($field_map['date'] ?? 'date'));
        $backup_date = sanitize_text_field($lookup($field_map['backup_date'] ?? 'backup_date'));
        $start_time = self::normalize_time(sanitize_text_field($lookup($field_map['start_time'] ?? 'start_time')));
        $duration = self::normalize_duration(sanitize_text_field($lookup($field_map['duration'] ?? 'duration')));

        // Hard requirements: name + (email OR phone)
        if (empty($name)) return;
        if (empty($email) && empty($phone)) return;
        if ($email && !is_email($email)) return;

        // Normalize/validate date formats (silently drop bad dates so the rest of the lead is captured)
        $requested_date = self::normalize_date($requested_date);
        $backup_date = self::normalize_date($backup_date);

        // Check blocked-date BEFORE creating the GCal event; record lead anyway so admin can review
        $is_blocked = $requested_date && OBM_DB::is_date_blocked($requested_date);

        $data = [
            'name' => $name,
            'email' => $email,
            'phone' => $phone,
            'requested_date' => $requested_date,
            'backup_date' => $backup_date,
            'start_time' => $start_time,
            'service_duration' => $duration,
            'guests' => intval($lookup($field_map['guests'] ?? 'guests')),
            'guests_under_6' => intval($lookup($field_map['guests_under_6'] ?? 'guests_under_6')),
            'message' => sanitize_textarea_field($lookup($field_map['message'] ?? 'message')),
            'status' => 'proposed',
            'payment_status' => 'none',
        ];

        $lead_id = OBM_DB::insert_lead($data);
        if (!$lead_id) {
            // Surface a hard failure to the admin so submissions aren't silently lost
            wp_mail(get_option('admin_email'), 'Omni Booking Manager: Lead insert FAILED',
                "Failed to insert lead from form submission.\nName: {$name}\nEmail: {$email}");
            return;
        }

        $lead = OBM_DB::get_lead($lead_id);
        $gcal = OBM_Google_Calendar::get_instance();
        if (!$is_blocked && $gcal->is_connected()) {
            $event = $gcal->create_event($lead);
            if ($event && isset($event['id'])) {
                OBM_DB::update_lead($lead_id, ['google_event_id' => $event['id']]);
            }
        }

        $admin_email = get_option('admin_email');
        $biz = obm_get('business_name', get_bloginfo('name'));
        if ($is_blocked) {
            wp_mail($admin_email, "{$biz} - Blocked-date request from {$name}",
                "Lead {$name} requested a BLOCKED date: {$requested_date}\nEmail: {$email}\nPhone: {$phone}\nNo calendar event was created.");
        }
        $subj = "{$biz} - New Inquiry: {$name}";
        // Every form field, so the notice matches what the customer submitted
        $start_display = $start_time !== '' ? date('g:i A', strtotime($start_time)) : '';
        $rows = [
            'Name' => $name,
            'Email' => $email,
            'Phone' => $phone,
            'Date' => (string) $requested_date,
            'Backup Date' => (string) $backup_date,
            'Number of Guests' => $data['guests'],
            'Guests under 6' => $data['guests_under_6'],
            'Desired Start Time' => $start_display,
            'Desired Duration' => $duration,
        ];
        $body = '';
        foreach ($rows as $label => $value) {
            $body .= "{$label}: {$value}\n";
        }
        $body .= "\nMessage:\n{$data['message']}\n";
        wp_mail($admin_email, $subj, $body);
    }

    /**
     * Accept YYYY-MM-DD, MM/DD/YYYY, or M/D/YYYY; return YYYY-MM-DD or null.
     *
     * Returns null (not '') so an unparseable date lands as SQL NULL. An empty
     * string coerces to '0000-00-00' in a DATE column on non-strict MySQL,
     * which then sorts ahead of every real booking and is indistinguishable
     * from a genuine date downstream.
     */
    private static function normalize_date($s) {
        $s = trim((string) $s);
        if ($s === '') return null;
        foreach (['Y-m-d', 'm/d/Y', 'n/j/Y', 'd/m/Y', 'M j, Y', 'F j, Y'] as $fmt) {
            $d = DateTime::createFromFormat($fmt, $s);
            if ($d && $d->format($fmt) === $s) return $d->format('Y-m-d');
        }
        // Last resort: let PHP try, but only accept a sane year.
        $ts = strtotime($s);
        if ($ts !== false) {
            $y = (int) date('Y', $ts);
            if ($y >= 2000 && $y <= 2100) return date('Y-m-d', $ts);
        }
        return null;
    }

    /**
     * Accept "10:00", "9:5", "1:30 PM", "13:00"; return 24-hour HH:MM or ''.
     * OBM_DB::normalize_start_time() zero-pads on insert; this handles meridiem.
     */
    private static function normalize_time($s) {
        $s = trim((string) $s);
        if ($s === '') return '';
        if (preg_match('/^(\d{1,2}):(\d{2})\s*([AaPp])\.?[Mm]\.?$/', $s, $m)) {
            $h = (int) $m[1] % 12;
            if (strtolower($m[3]) === 'p') $h += 12;
            return sprintf('%02d:%s', $h, $m[2]);
        }
        if (preg_match('/^(\d{1,2}):(\d{2})$/', $s, $m)) {
            $h = (int) $m[1];
            if ($h < 0 || $h > 23 || (int) $m[2] > 59) return '';
            return sprintf('%02d:%s', $h, $m[2]);
        }
        return '';
    }

    /**
     * Reconcile whatever the form sends with the configured duration_options.
     *
     * The Elementor field may send a bare number ("4", "1.5") or the full label
     * ("4 Hours"). Accepting both means the form and the plugin can be edited
     * independently without silently dropping the value.
     */
    private static function normalize_duration($s) {
        $s = trim((string) $s);
        if ($s === '' || $s === '0') return '';

        $options = array_filter(array_map('trim', explode(',', (string) obm_get('duration_options', ''))));

        // Already an exact configured option (case-insensitive).
        foreach ($options as $opt) {
            if (strcasecmp($opt, $s) === 0) return $opt;
        }

        // Numeric (or numeric-leading) input: match the option with the same value.
        if (preg_match('/^(\d+(?:\.\d+)?)/', $s, $m)) {
            $num = (float) $m[1];
            foreach ($options as $opt) {
                if (preg_match('/^(\d+(?:\.\d+)?)/', $opt, $om) && (float) $om[1] === $num) {
                    return $opt;
                }
            }
            // No configured match — synthesise a sensible label.
            $pretty = rtrim(rtrim(number_format($num, 2, '.', ''), '0'), '.');
            return $pretty . ($num === 1.0 ? ' Hour' : ' Hours');
        }

        // Non-numeric free text ("Half Day"): keep as given.
        return $s;
    }
}
