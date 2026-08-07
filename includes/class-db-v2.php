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

        if (empty($errors)) {
            update_option('obm_db_version', '2.2.0');
        } else {
            error_log('OBM: V2 upgrade encountered errors: ' . implode('; ', $errors));
        }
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
