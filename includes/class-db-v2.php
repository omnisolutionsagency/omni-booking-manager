<?php
/**
 * V2 schema upgrade. Idempotent — safe to re-run.
 * Only bumps obm_db_version when every step succeeds.
 */
class OBM_DB_V2 {
    public static function upgrade() {
        global $wpdb;
        $p = OBM_DB::get_prefix();
        $c = $wpdb->get_charset_collate();
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $errors = [];

        // ---- Add columns to existing tables ----
        self::add_column_if_missing("{$p}leads", 'stripe_invoice_id', "VARCHAR(255) DEFAULT ''", 'google_event_id', $errors);
        self::add_column_if_missing("{$p}leads", 'stripe_payment_intent', "VARCHAR(255) DEFAULT ''", 'stripe_invoice_id', $errors);
        self::add_column_if_missing("{$p}leads", 'waiver_status', "VARCHAR(20) DEFAULT 'pending'", 'stripe_payment_intent', $errors);
        self::add_column_if_missing("{$p}leads", 'waiver_token', 'VARCHAR(64) DEFAULT NULL', 'waiver_status', $errors);
        self::add_column_if_missing("{$p}leads", 'portal_token', 'VARCHAR(64) DEFAULT NULL', 'waiver_token', $errors);
        self::add_column_if_missing("{$p}leads", 'deposit_amount', 'DECIMAL(10,2) DEFAULT 0', 'payment_status', $errors);
        self::add_column_if_missing("{$p}leads", 'total_amount', 'DECIMAL(10,2) DEFAULT 0', 'deposit_amount', $errors);
        self::add_column_if_missing("{$p}staff", 'receive_digest', 'TINYINT DEFAULT 1', 'active', $errors);

        // ---- Create v2 tables ----
        dbDelta("CREATE TABLE {$p}payments (
            id int NOT NULL AUTO_INCREMENT,
            lead_id int NOT NULL,
            type varchar(20) NOT NULL DEFAULT 'deposit',
            amount decimal(10,2) NOT NULL DEFAULT 0,
            stripe_id varchar(255) DEFAULT '',
            status varchar(20) DEFAULT 'pending',
            refunded tinyint DEFAULT 0,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY lead_id_status (lead_id, status),
            KEY stripe_id (stripe_id)
        ) $c");

        dbDelta("CREATE TABLE {$p}waivers (
            id int NOT NULL AUTO_INCREMENT,
            lead_id int NOT NULL,
            signature_data longtext,
            signed_name varchar(255) DEFAULT '',
            signed_at datetime DEFAULT NULL,
            ip_address varchar(45) DEFAULT '',
            waiver_text longtext,
            signature_hash varchar(64) DEFAULT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY lead_id (lead_id)
        ) $c");

        dbDelta("CREATE TABLE {$p}email_templates (
            id int NOT NULL AUTO_INCREMENT,
            slug varchar(50) NOT NULL,
            name varchar(100) NOT NULL,
            subject varchar(255) NOT NULL,
            body longtext NOT NULL,
            trigger_event varchar(50) DEFAULT '',
            delay_days int DEFAULT 0,
            active tinyint DEFAULT 1,
            PRIMARY KEY  (id),
            UNIQUE KEY slug (slug)
        ) $c");

        dbDelta("CREATE TABLE {$p}email_log (
            id int NOT NULL AUTO_INCREMENT,
            lead_id int NOT NULL,
            template_slug varchar(50) DEFAULT '',
            subject varchar(255) DEFAULT '',
            recipient varchar(190) DEFAULT '',
            status varchar(20) DEFAULT 'sent',
            sent_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY lead_id_slug (lead_id, template_slug),
            KEY sent_at (sent_at)
        ) $c");

        dbDelta("CREATE TABLE {$p}sms_log (
            id int NOT NULL AUTO_INCREMENT,
            lead_id int NOT NULL,
            phone varchar(100) DEFAULT '',
            message text,
            status varchar(20) DEFAULT 'sent',
            twilio_sid varchar(255) DEFAULT '',
            sent_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY lead_id (lead_id)
        ) $c");

        // Backfill signature_hash column on legacy waiver rows (defensive: created before tamper protection)
        self::add_column_if_missing("{$p}waivers", 'signature_hash', 'VARCHAR(64) DEFAULT NULL', 'waiver_text', $errors);

        // ---- Data normalization ----
        // Empty tokens → NULL so UNIQUE KEY can be added
        $wpdb->query("UPDATE {$p}leads SET waiver_token = NULL WHERE waiver_token = ''");
        $wpdb->query("UPDATE {$p}leads SET portal_token = NULL WHERE portal_token = ''");
        // Zero-pad single-digit hour start_times so VARCHAR sorts chronologically
        $wpdb->query("UPDATE {$p}leads SET start_time = CONCAT('0', start_time)
                      WHERE start_time REGEXP '^[0-9]:[0-9]{2}$'");

        // ---- Indexes (idempotent, after data is clean) ----
        self::add_unique_if_missing("{$p}leads", 'waiver_token', 'waiver_token', $errors);
        self::add_unique_if_missing("{$p}leads", 'portal_token', 'portal_token', $errors);
        self::add_index_if_missing("{$p}leads", 'requested_date', 'requested_date', $errors);
        self::add_index_if_missing("{$p}leads", 'status', 'status', $errors);
        self::add_index_if_missing("{$p}leads", 'email', 'email', $errors);
        self::add_index_if_missing("{$p}leads", 'staff_id', 'staff_id', $errors);
        self::add_index_if_missing("{$p}payments", 'lead_id_status', 'lead_id, status', $errors);
        self::add_index_if_missing("{$p}email_log", 'lead_id_slug', 'lead_id, template_slug', $errors);
        self::add_unique_if_missing("{$p}email_templates", 'slug', 'slug', $errors);

        // ---- Seed default email templates (race-safe: INSERT IGNORE relies on UNIQUE KEY slug) ----
        if (!get_option('obm_templates_seeded')) {
            self::seed_templates();
            update_option('obm_templates_seeded', 1);
        }

        // ---- 2.2.0 data repair ----
        self::migrate_2_2_0();

        if (empty($errors)) {
            update_option('obm_db_version', '2.2.0');
        } else {
            error_log('OBM: V2 upgrade encountered errors: ' . implode('; ', $errors));
        }
    }

    /**
     * 2.2.0 data repair. Idempotent — only ever fills blanks.
     *
     *  1. '0000-00-00' booking dates become NULL. They were produced by the old
     *     form handler passing unparseable input straight into a DATE column,
     *     and they sort ahead of every real booking.
     *  2. Leads created from an Elementor submission that carried a start time
     *     or duration get those values backfilled, and the detected field IDs
     *     are written into field_mapping so future submissions map themselves
     *     without anyone re-running the setup wizard.
     */
    public static function migrate_2_2_0() {
        global $wpdb;
        $p = OBM_DB::get_prefix();

        // --- 1. Zero dates -> NULL ---
        foreach (['requested_date', 'backup_date'] as $col) {
            // Comparing to '0000-00-00' errors under NO_ZERO_DATE, so match the
            // string form instead — works on both strict and legacy servers.
            $wpdb->query("UPDATE {$p}leads SET `$col` = NULL WHERE CAST(`$col` AS CHAR) = '0000-00-00'");
        }

        // --- 2. Backfill start_time / service_duration from Elementor ---
        $subs = $wpdb->prefix . 'e_submissions';
        $vals = $wpdb->prefix . 'e_submissions_values';
        if ($wpdb->get_var("SHOW TABLES LIKE '$subs'") !== $subs) return;

        $settings = get_option('obm_settings', []);
        $mapping  = isset($settings['field_mapping']) && is_array($settings['field_mapping'])
            ? $settings['field_mapping'] : [];
        $form_id  = isset($settings['elementor_form_id']) ? $settings['elementor_form_id'] : '';

        $time_key = isset($mapping['start_time']) ? $mapping['start_time'] : '';
        $dur_key  = isset($mapping['duration'])   ? $mapping['duration']   : '';

        // Nothing mapped yet: infer from the newest submission, considering only
        // keys not already claimed by another field. Guests and duration are both
        // bare numbers, so excluding mapped keys is what makes this unambiguous.
        if ($time_key === '' || $dur_key === '') {
            $latest = $form_id
                ? $wpdb->get_var($wpdb->prepare("SELECT id FROM $subs WHERE element_id=%s ORDER BY id DESC LIMIT 1", $form_id))
                : $wpdb->get_var("SELECT id FROM $subs ORDER BY id DESC LIMIT 1");
            if ($latest) {
                $claimed = array_map('strval', array_values($mapping));
                $rows = $wpdb->get_results($wpdb->prepare(
                    "SELECT `key`, value FROM $vals WHERE submission_id=%d", $latest));
                foreach ($rows as $r) {
                    if (in_array((string) $r->key, $claimed, true)) continue;
                    $v = trim((string) $r->value);
                    if ($v === '') continue;
                    if ($time_key === '' && preg_match('/^([01]?\d|2[0-3]):[0-5]\d$/', $v)) {
                        $time_key = $r->key;
                        continue;
                    }
                    if ($dur_key === '' && preg_match('/^\d+(\.\d+)?$/', $v) && (float) $v <= 24) {
                        $dur_key = $r->key;
                    }
                }
                // Persist so the live form maps itself from here on.
                $changed = false;
                if ($time_key !== '' && empty($mapping['start_time'])) { $mapping['start_time'] = $time_key; $changed = true; }
                if ($dur_key !== ''  && empty($mapping['duration']))   { $mapping['duration']   = $dur_key;  $changed = true; }
                if ($changed) {
                    $settings['field_mapping'] = $mapping;
                    update_option('obm_settings', $settings);
                    error_log('OBM 2.2.0: auto-mapped form fields — start_time=' . $time_key . ' duration=' . $dur_key);
                }
            }
        }
        if ($time_key === '' && $dur_key === '') return;

        // Only leads that are still missing the value, matched to the single
        // submission raised within 5 minutes of the lead being created.
        $targets = $wpdb->get_results(
            "SELECT id, created_at FROM {$p}leads
             WHERE (start_time IS NULL OR start_time = '')
                OR (service_duration IS NULL OR service_duration = '')"
        );
        $filled = 0;
        foreach ($targets as $lead) {
            $matches = $wpdb->get_col($wpdb->prepare(
                "SELECT id FROM $subs WHERE ABS(TIMESTAMPDIFF(SECOND, created_at, %s)) <= 300",
                $lead->created_at
            ));
            if (count($matches) !== 1) continue;   // ambiguous — leave it alone
            $sid = (int) $matches[0];

            $data = [];
            if ($time_key !== '') {
                $t = $wpdb->get_var($wpdb->prepare(
                    "SELECT value FROM $vals WHERE submission_id=%d AND `key`=%s LIMIT 1", $sid, $time_key));
                $t = OBM_DB::normalize_start_time(trim((string) $t));
                if ($t !== '' && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t)) $data['start_time'] = $t;
            }
            if ($dur_key !== '') {
                $d = $wpdb->get_var($wpdb->prepare(
                    "SELECT value FROM $vals WHERE submission_id=%d AND `key`=%s LIMIT 1", $sid, $dur_key));
                $d = self::duration_label(trim((string) $d));
                if ($d !== '') $data['service_duration'] = $d;
            }
            if (!$data) continue;

            // Never overwrite a value someone has already set by hand.
            $cur = $wpdb->get_row($wpdb->prepare(
                "SELECT start_time, service_duration FROM {$p}leads WHERE id=%d", $lead->id));
            if (isset($data['start_time']) && !empty($cur->start_time)) unset($data['start_time']);
            if (isset($data['service_duration']) && !empty($cur->service_duration)) unset($data['service_duration']);
            if (!$data) continue;

            $wpdb->update($p . 'leads', $data, ['id' => (int) $lead->id]);
            $filled++;
        }
        if ($filled) error_log("OBM 2.2.0: backfilled time/duration on {$filled} lead(s)");
    }

    /** Map a raw duration value onto the configured duration_options label. */
    private static function duration_label($s) {
        if ($s === '' || $s === '0') return '';
        $options = array_filter(array_map('trim', explode(',', (string) obm_get('duration_options', ''))));
        foreach ($options as $opt) {
            if (strcasecmp($opt, $s) === 0) return $opt;
        }
        if (preg_match('/^(\d+(?:\.\d+)?)/', $s, $m)) {
            $num = (float) $m[1];
            foreach ($options as $opt) {
                if (preg_match('/^(\d+(?:\.\d+)?)/', $opt, $om) && (float) $om[1] === $num) return $opt;
            }
            $pretty = rtrim(rtrim(number_format($num, 2, '.', ''), '0'), '.');
            return $pretty . ($num === 1.0 ? ' Hour' : ' Hours');
        }
        return $s;
    }

    private static function add_column_if_missing($table, $col, $type, $after, &$errors) {
        global $wpdb;
        if (!$wpdb->get_var("SHOW TABLES LIKE '$table'")) return; // table doesn't exist yet
        $cols = $wpdb->get_col("DESCRIBE `$table`", 0);
        if (in_array($col, (array) $cols, true)) return;
        $after_clause = $after ? "AFTER `$after`" : '';
        $r = $wpdb->query("ALTER TABLE `$table` ADD COLUMN `$col` $type $after_clause");
        if ($r === false) $errors[] = "ADD COLUMN $table.$col: " . $wpdb->last_error;
    }

    private static function add_index_if_missing($table, $name, $cols, &$errors) {
        global $wpdb;
        if (!$wpdb->get_var("SHOW TABLES LIKE '$table'")) return;
        $existing = $wpdb->get_results("SHOW INDEX FROM `$table` WHERE Key_name = '$name'");
        if (!empty($existing)) return;
        $r = $wpdb->query("ALTER TABLE `$table` ADD INDEX `$name` ($cols)");
        if ($r === false) $errors[] = "ADD INDEX $table.$name: " . $wpdb->last_error;
    }

    private static function add_unique_if_missing($table, $name, $cols, &$errors) {
        global $wpdb;
        if (!$wpdb->get_var("SHOW TABLES LIKE '$table'")) return;
        $existing = $wpdb->get_results("SHOW INDEX FROM `$table` WHERE Key_name = '$name'");
        if (!empty($existing)) return;
        $r = $wpdb->query("ALTER TABLE `$table` ADD UNIQUE KEY `$name` ($cols)");
        if ($r === false) $errors[] = "ADD UNIQUE $table.$name: " . $wpdb->last_error;
    }

    private static function seed_templates() {
        global $wpdb;
        $p = OBM_DB::get_prefix();
        $biz_tag = '{business_name}';
        $templates = [
            [
                'slug' => 'welcome',
                'name' => 'Booking Confirmation',
                'subject' => 'Your booking is confirmed!',
                'body' => "Hi {client_name},\n\nGreat news! Your booking for {date} has been confirmed.\n\nDetails:\n- Date: {date}\n- Time: {time}\n- Guests: {guests}\n- {staff_label}: {staff_name}\n\nIf you have any questions, feel free to reply to this email.\n\nSee you soon!\n{$biz_tag}",
                'trigger_event' => 'on_booked',
                'delay_days' => 0,
            ],
            [
                'slug' => 'reminder_7d',
                'name' => '7-Day Reminder',
                'subject' => 'Your booking is coming up in one week!',
                'body' => "Hi {client_name},\n\nJust a friendly reminder that your booking is coming up in one week on {date}.\n\nPlease make sure to:\n- Arrive 15 minutes early\n- Let us know if your party size has changed\n\nSee you soon!\n{$biz_tag}",
                'trigger_event' => 'reminder',
                'delay_days' => -7,
            ],
            [
                'slug' => 'reminder_1d',
                'name' => '1-Day Reminder',
                'subject' => 'See you tomorrow!',
                'body' => "Hi {client_name},\n\nThis is a reminder that your booking is tomorrow, {date}!\n\nTime: {time}\nGuests: {guests}\n\nWe look forward to seeing you!\n{$biz_tag}",
                'trigger_event' => 'reminder',
                'delay_days' => -1,
            ],
            [
                'slug' => 'thank_you',
                'name' => 'Post-Trip Thank You',
                'subject' => 'Thanks for joining us!',
                'body' => "Hi {client_name},\n\nThank you for choosing {$biz_tag}! We hope you had an amazing time.\n\nWe would love to hear about your experience. If you have a moment, please leave us a review:\n{review_link}\n\nHope to see you again!\n{$biz_tag}",
                'trigger_event' => 'post_trip',
                'delay_days' => 1,
            ],
            [
                'slug' => 'deposit_reminder',
                'name' => 'Deposit Reminder',
                'subject' => 'Deposit needed to confirm your booking',
                'body' => "Hi {client_name},\n\nWe noticed we haven't received your deposit yet for your booking on {date}.\n\nPlease complete your payment to confirm your reservation:\n{payment_link}\n\nIf you have any questions, just reply to this email.\n\n{$biz_tag}",
                'trigger_event' => 'deposit_reminder',
                'delay_days' => 2,
            ],
        ];
        foreach ($templates as $t) {
            $wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO {$p}email_templates (slug, name, subject, body, trigger_event, delay_days, active)
                 VALUES (%s, %s, %s, %s, %s, %d, 1)",
                $t['slug'], $t['name'], $t['subject'], $t['body'], $t['trigger_event'], $t['delay_days']
            ));
        }
    }
}
