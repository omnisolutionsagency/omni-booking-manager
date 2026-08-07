<?php
class OBM_DB {
    public static function get_prefix() {
        global $wpdb;
        return $wpdb->prefix . 'obm_';
    }

    public static function create_tables() {
        global $wpdb;
        $p = self::get_prefix();
        $c = $wpdb->get_charset_collate();
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        // NOTE: dbDelta requires `PRIMARY KEY  (col)` (two spaces) as a separate clause,
        // and lowercase types; do not use inline `... PRIMARY KEY`.
        dbDelta("CREATE TABLE {$p}leads (
            id int NOT NULL AUTO_INCREMENT,
            name varchar(255) NOT NULL,
            email varchar(190) NOT NULL DEFAULT '',
            phone varchar(100) DEFAULT '',
            requested_date date DEFAULT NULL,
            start_time varchar(5) DEFAULT '',
            backup_date date DEFAULT NULL,
            guests int DEFAULT 0,
            guests_under_6 int DEFAULT 0,
            message text,
            status varchar(20) DEFAULT 'proposed',
            service_duration varchar(50) DEFAULT '',
            payment_status varchar(20) DEFAULT 'none',
            deposit_amount decimal(10,2) DEFAULT 0,
            total_amount decimal(10,2) DEFAULT 0,
            staff_id int DEFAULT 0,
            google_event_id varchar(255) DEFAULT '',
            stripe_invoice_id varchar(255) DEFAULT '',
            stripe_payment_intent varchar(255) DEFAULT '',
            waiver_status varchar(20) DEFAULT 'pending',
            waiver_token varchar(64) DEFAULT NULL,
            portal_token varchar(64) DEFAULT NULL,
            notes text,
            duplicate_flag tinyint DEFAULT 0,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY requested_date (requested_date),
            KEY status (status),
            KEY email (email),
            KEY staff_id (staff_id),
            UNIQUE KEY waiver_token (waiver_token),
            UNIQUE KEY portal_token (portal_token)
        ) $c");

        dbDelta("CREATE TABLE {$p}staff (
            id int NOT NULL AUTO_INCREMENT,
            name varchar(255) NOT NULL,
            phone varchar(100) DEFAULT '',
            email varchar(190) DEFAULT '',
            active tinyint DEFAULT 1,
            receive_digest tinyint DEFAULT 1,
            PRIMARY KEY  (id),
            KEY active (active)
        ) $c");

        dbDelta("CREATE TABLE {$p}blocked_dates (
            id int NOT NULL AUTO_INCREMENT,
            date_start date NOT NULL,
            date_end date NOT NULL,
            reason varchar(255) DEFAULT '',
            PRIMARY KEY  (id),
            KEY date_start (date_start)
        ) $c");
    }

    /** Canonical timestamp helper — always UTC for storage. Convert on display only. */
    public static function now() {
        return gmdate('Y-m-d H:i:s');
    }

    public static function insert_lead($data) {
        global $wpdb;
        $email = $data['email'] ?? '';
        $phone = $data['phone'] ?? '';
        if ($email !== '' || $phone !== '') {
            $dup = $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM " . self::get_prefix() . "leads WHERE (email <> '' AND email=%s) OR (phone <> '' AND phone=%s)",
                $email, $phone
            ));
            $data['duplicate_flag'] = $dup > 0 ? 1 : 0;
        } else {
            $data['duplicate_flag'] = 0;
        }
        if (isset($data['start_time'])) {
            $data['start_time'] = self::normalize_start_time($data['start_time']);
        }
        $data['created_at'] = self::now();
        $data['updated_at'] = self::now();
        $wpdb->insert(self::get_prefix() . 'leads', $data);
        return $wpdb->insert_id;
    }

    /** Zero-pad H:MM to HH:MM so VARCHAR sorting matches chronological order. */
    public static function normalize_start_time($s) {
        $s = trim((string) $s);
        if ($s === '') return '';
        if (preg_match('/^(\d{1,2}):(\d{2})$/', $s, $m)) {
            $h = max(0, min(23, (int) $m[1]));
            return sprintf('%02d:%s', $h, $m[2]);
        }
        return $s;
    }

    /**
     * Sort keys callers may request, mapped to real ORDER BY clauses.
     *
     * Keys are part of the public REST contract — never interpolate a caller
     * value into SQL, always look it up here. `id` is appended as a stable
     * tiebreaker so paging can't repeat or skip rows when two leads share a
     * timestamp or booking date.
     */
    public static function get_orderby_map() {
        return [
            // Newest enquiry first. Default for list views: a lead that just
            // arrived must be visible without hunting for its booking date.
            'date_of_entry' => 'created_at',
            'booking_date'  => 'requested_date',
            'name'          => 'name',
        ];
    }

    /**
     * Build the shared WHERE clause for lead queries.
     *
     * Each fragment is prepared individually and the assembled string is passed
     * straight to get_results()/get_var() — do NOT run the result through
     * prepare() again.
     */
    private static function build_leads_where($args) {
        global $wpdb;
        $where = [];
        if (!empty($args['status'])) {
            $where[] = $wpdb->prepare("status=%s", $args['status']);
        }
        if (!empty($args['month'])) {
            $where[] = $wpdb->prepare("DATE_FORMAT(requested_date,'%%Y-%%m')=%s", $args['month']);
        }
        if (!empty($args['waiver_status'])) {
            if ($args['waiver_status'] === 'pending') {
                $where[] = "waiver_status IN ('pending','') AND status IN ('proposed','booked')";
            } else {
                $where[] = $wpdb->prepare("waiver_status=%s", $args['waiver_status']);
            }
        }
        // Free-text search across the fields staff actually search by.
        if (isset($args['search']) && trim((string) $args['search']) !== '') {
            $like = '%' . $wpdb->esc_like(trim((string) $args['search'])) . '%';
            $where[] = $wpdb->prepare(
                '(name LIKE %s OR email LIKE %s OR phone LIKE %s)',
                $like, $like, $like
            );
        }
        return $where ? ' WHERE ' . implode(' AND ', $where) : '';
    }

    public static function get_leads($args = []) {
        global $wpdb;
        $t = self::get_prefix() . 'leads';
        $sql = "SELECT * FROM $t" . self::build_leads_where($args);

        // ---- ORDER BY (allowlisted) ----
        $map = self::get_orderby_map();
        $key = isset($args['orderby']) ? (string) $args['orderby'] : '';
        if (isset($map[$key])) {
            $col = $map[$key];
            $dir = (isset($args['order']) && strtoupper((string) $args['order']) === 'ASC') ? 'ASC' : 'DESC';
            // Zero/NULL booking dates are data errors, not "earliest" bookings —
            // keep them off the top of the list whichever direction we sort.
            if ($col === 'requested_date') {
                $sql .= " ORDER BY (requested_date IS NULL OR requested_date='0000-00-00') ASC,"
                      . " requested_date $dir, start_time $dir, id DESC";
            } else {
                $sql .= " ORDER BY $col $dir, id DESC";
            }
        } else {
            // Legacy/default: chronological by booking date. Used by the
            // calendar and any caller that doesn't ask for something else.
            $sql .= ' ORDER BY requested_date ASC, start_time ASC, id DESC';
        }

        if (!empty($args['limit'])) {
            $sql .= $wpdb->prepare(' LIMIT %d', $args['limit']);
            if (isset($args['offset']) && (int) $args['offset'] > 0) {
                $sql .= $wpdb->prepare(' OFFSET %d', (int) $args['offset']);
            }
        }
        return $wpdb->get_results($sql);
    }

    /** Total rows matching the same filters, for pagination headers. */
    public static function count_leads($args = []) {
        global $wpdb;
        $t = self::get_prefix() . 'leads';
        return (int) $wpdb->get_var("SELECT COUNT(*) FROM $t" . self::build_leads_where($args));
    }

    /**
     * Return counts of leads grouped by status as ['status' => int].
     * One query instead of N full table scans.
     */
    public static function get_stats() {
        global $wpdb;
        $t = self::get_prefix() . 'leads';
        $rows = $wpdb->get_results("SELECT status, COUNT(*) AS c FROM $t GROUP BY status");
        $out = [];
        if ($rows) {
            foreach ($rows as $r) {
                $out[(string) $r->status] = (int) $r->c;
            }
        }
        return $out;
    }

    public static function get_lead($id) {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM " . self::get_prefix() . "leads WHERE id=%d", $id));
    }

    public static function update_lead($id, $data) {
        global $wpdb;
        if (isset($data['start_time'])) {
            $data['start_time'] = self::normalize_start_time($data['start_time']);
        }
        $data['updated_at'] = self::now();
        return $wpdb->update(self::get_prefix() . 'leads', $data, ['id' => $id]);
    }

    public static function get_staff($active_only = true) {
        global $wpdb;
        $sql = "SELECT * FROM " . self::get_prefix() . "staff";
        if ($active_only) $sql .= ' WHERE active=1';
        return $wpdb->get_results($sql . ' ORDER BY name ASC');
    }

    public static function insert_staff($data) {
        global $wpdb;
        $wpdb->insert(self::get_prefix() . 'staff', $data);
        return $wpdb->insert_id;
    }

    public static function update_staff($id, $data) {
        global $wpdb;
        return $wpdb->update(self::get_prefix() . 'staff', $data, ['id' => $id]);
    }

    public static function get_staff_member($id) {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM " . self::get_prefix() . "staff WHERE id=%d", $id));
    }

    public static function get_blocked_dates() {
        global $wpdb;
        return $wpdb->get_results("SELECT * FROM " . self::get_prefix() . "blocked_dates ORDER BY date_start ASC");
    }

    public static function insert_blocked_date($data) {
        global $wpdb;
        $wpdb->insert(self::get_prefix() . 'blocked_dates', $data);
        return $wpdb->insert_id;
    }

    public static function delete_blocked_date($id) {
        global $wpdb;
        return $wpdb->delete(self::get_prefix() . 'blocked_dates', ['id' => $id]);
    }

    public static function is_date_blocked($date) {
        global $wpdb;
        return (bool) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM " . self::get_prefix() . "blocked_dates WHERE %s BETWEEN date_start AND date_end", $date
        ));
    }

    public static function get_leads_by_date_range($start, $end) {
        global $wpdb;
        $t = self::get_prefix() . 'leads';
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM $t WHERE requested_date BETWEEN %s AND %s AND status IN ('proposed','booked') ORDER BY requested_date, start_time",
            $start, $end
        ));
    }
}
