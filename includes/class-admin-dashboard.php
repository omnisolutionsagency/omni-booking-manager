<?php
class OBM_Admin_Dashboard {
    private static $instance = null;
    public static function get_instance() {
        if (null === self::$instance) self::$instance = new self();
        return self::$instance;
    }
    private function __construct() {
        add_action('admin_menu', [$this, 'add_menu']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);
    }

    public function enqueue_assets($hook) {
        if (strpos($hook, 'obm') === false) return;
        wp_enqueue_style('obm-admin', OBM_PLUGIN_URL . 'assets/css/admin.css', [], OBM_VERSION);
        wp_enqueue_script('obm-admin', OBM_PLUGIN_URL . 'assets/js/admin.js', ['jquery'], OBM_VERSION, true);
        wp_localize_script('obm-admin', 'obm', [
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('obm_nonce'),
            'brand_color' => obm_get('brand_color', '#2c5f2d'),
        ]);
    }

    public function add_menu() {
        if (!obm_is_setup_complete()) return;
        $cap = 'obm_manage_bookings';
        $staff_label = obm_get('staff_label', 'Staff');
        add_menu_page('Bookings', 'Bookings', $cap, 'obm-dashboard', [$this, 'render_dashboard'], 'dashicons-calendar-alt', 30);
        add_submenu_page('obm-dashboard', 'All Leads', 'All Leads', $cap, 'obm-dashboard', [$this, 'render_dashboard']);
        add_submenu_page('obm-dashboard', 'Add Booking', 'Add Booking', $cap, 'obm-add-booking', [OBM_Admin_Add_Booking::get_instance(), 'render']);
        add_submenu_page('obm-dashboard', $staff_label, $staff_label, $cap, 'obm-staff', [OBM_Admin_Staff::get_instance(), 'render']);
        add_submenu_page('obm-dashboard', 'Blocked Dates', 'Blocked Dates', $cap, 'obm-blocked-dates', [OBM_Admin_Blocked_Dates::get_instance(), 'render']);
        add_submenu_page('obm-dashboard', 'Settings', 'Settings', 'manage_options', 'obm-settings', [OBM_Admin_Settings::get_instance(), 'render']);
    }

    private function get_duration_options() {
        $raw = obm_get('duration_options', '1 Hour, 1.5 Hours, 2 Hours, 2.5 Hours, 3 Hours, 3.5 Hours, 4 Hours');
        return array_map('trim', explode(',', $raw));
    }

    private function render_calendar() {
        $month = isset($_GET['cal_month']) ? sanitize_text_field($_GET['cal_month']) : date('Y-m');
        $year = intval(substr($month, 0, 4));
        $mon = intval(substr($month, 5, 2));
        $first_day = mktime(0, 0, 0, $mon, 1, $year);
        $days_in_month = date('t', $first_day);
        $start_dow = date('w', $first_day);
        $prev = date('Y-m', mktime(0, 0, 0, $mon - 1, 1, $year));
        $next = date('Y-m', mktime(0, 0, 0, $mon + 1, 1, $year));
        $start_date = date('Y-m-d', $first_day);
        $end_date = date('Y-m-t', $first_day);
        $leads = OBM_DB::get_leads_by_date_range($start_date, $end_date);
        $blocked = OBM_DB::get_blocked_dates();

        $by_date = [];
        foreach ($leads as $l) {
            $d = $l->requested_date;
            if (!isset($by_date[$d])) $by_date[$d] = [];
            $by_date[$d][] = $l;
        }
        $blocked_days = [];
        foreach ($blocked as $b) {
            $s = strtotime($b->date_start);
            $e = strtotime($b->date_end);
            for ($t = $s; $t <= $e; $t += 86400) {
                $blocked_days[date('Y-m-d', $t)] = $b->reason;
            }
        }
        ?>
        <div class="obm-calendar-wrap">
        <div class="obm-cal-nav">
            <a href="?page=obm-dashboard&cal_month=<?php echo $prev; ?>" class="button">&laquo; Prev</a>
            <h3><?php echo date('F Y', $first_day); ?></h3>
            <a href="?page=obm-dashboard&cal_month=<?php echo $next; ?>" class="button">Next &raquo;</a>
        </div>
        <table class="obm-cal-table">
        <thead><tr><th>Sun</th><th>Mon</th><th>Tue</th><th>Wed</th><th>Thu</th><th>Fri</th><th>Sat</th></tr></thead>
        <tbody><tr>
        <?php
        for ($i = 0; $i < $start_dow; $i++) echo '<td class="obm-cal-empty"></td>';
        for ($day = 1; $day <= $days_in_month; $day++):
            $date_str = sprintf('%04d-%02d-%02d', $year, $mon, $day);
            $is_blocked = isset($blocked_days[$date_str]);
            $has_leads = isset($by_date[$date_str]);
            $cls = 'obm-cal-day';
            if ($is_blocked) $cls .= ' obm-cal-blocked';
            if ($date_str === date('Y-m-d')) $cls .= ' obm-cal-today';
        ?>
            <td class="<?php echo $cls; ?>">
            <span class="obm-cal-num"><?php echo $day; ?></span>
            <?php if ($has_leads): foreach ($by_date[$date_str] as $ev): ?>
            <a href="#obm-detail-<?php echo $ev->id; ?>" class="obm-cal-event obm-cal-<?php echo $ev->status; ?>" data-lead-id="<?php echo $ev->id; ?>" style="text-decoration:none;color:inherit;display:block;cursor:pointer;">
                <?php echo esc_html($ev->name); ?>
                <?php if ($ev->start_time): ?><small><?php echo esc_html($ev->start_time); ?></small><?php endif; ?>
            </a>
            <?php endforeach; endif; ?>
            <?php if ($is_blocked): ?><div class="obm-cal-block-label">Blocked</div><?php endif; ?>
            </td>
        <?php
            if (($start_dow + $day) % 7 === 0 && $day < $days_in_month) echo '</tr><tr>';
        endfor;
        $remaining = (7 - ($start_dow + $days_in_month) % 7) % 7;
        for ($i = 0; $i < $remaining; $i++) echo '<td class="obm-cal-empty"></td>';
        ?>
        </tr></tbody></table></div>
        <?php
    }

    /** Build a dashboard URL preserving the current filter/search state. */
    private function dash_url($overrides = []) {
        $keep = [];
        foreach (['status', 'waiver', 's', 'orderby', 'order'] as $k) {
            if (isset($_GET[$k]) && $_GET[$k] !== '') $keep[$k] = sanitize_text_field(wp_unslash($_GET[$k]));
        }
        $args = array_merge(['page' => 'obm-dashboard'], $keep, $overrides);
        $args = array_filter($args, function ($v) { return $v !== '' && $v !== null; });
        return admin_url('admin.php?' . http_build_query($args));
    }

    /** Sortable column header that flips direction when it's the active sort. */
    private function sort_link($key, $label) {
        $cur = isset($_GET['orderby']) ? sanitize_text_field(wp_unslash($_GET['orderby'])) : 'date_of_entry';
        $dir = (isset($_GET['order']) && strtoupper($_GET['order']) === 'ASC') ? 'ASC' : 'DESC';
        $is_active = ($cur === $key);
        $next = ($is_active && $dir === 'DESC') ? 'ASC' : 'DESC';
        $arrow = $is_active ? ($dir === 'DESC' ? ' &darr;' : ' &uarr;') : '';
        return '<a href="' . esc_url($this->dash_url(['orderby' => $key, 'order' => $next])) . '">'
            . esc_html($label) . $arrow . '</a>';
    }

    public function render_dashboard() {
        $status = isset($_GET['status']) ? sanitize_text_field($_GET['status']) : '';
        $waiver_filter = isset($_GET['waiver']) ? sanitize_text_field($_GET['waiver']) : '';
        $search = isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : '';
        $orderby = isset($_GET['orderby']) ? sanitize_text_field(wp_unslash($_GET['orderby'])) : 'date_of_entry';
        $order = (isset($_GET['order']) && strtoupper($_GET['order']) === 'ASC') ? 'ASC' : 'DESC';

        $args = [];
        if ($status) $args['status'] = $status;
        if ($waiver_filter) $args['waiver_status'] = $waiver_filter;
        if ($search !== '') $args['search'] = $search;
        $args['orderby'] = $orderby;
        $args['order'] = $order;

        $leads = OBM_DB::get_leads($args);
        $match_count = count($leads);
        $staff_list = OBM_DB::get_staff();
        $staff_label = obm_get('staff_label', 'Staff');
        $durations = $this->get_duration_options();
        // COUNT(*) rather than fetching every row four times.
        $counts = [
            'proposed' => OBM_DB::count_leads(['status' => 'proposed']),
            'booked' => OBM_DB::count_leads(['status' => 'booked']),
            'declined' => OBM_DB::count_leads(['status' => 'declined']),
            'completed' => OBM_DB::count_leads(['status' => 'completed'])
        ];
        $waivers_active = class_exists('OBM_Integration_Waivers') && OBM_Integrations::get_instance()->is_active('waivers');
        $waiver_counts = [];
        if ($waivers_active) {
            global $wpdb;
            $t = OBM_DB::get_prefix() . 'leads';
            $waiver_counts['pending'] = (int) $wpdb->get_var("SELECT COUNT(*) FROM $t WHERE waiver_status IN ('pending','') AND status IN ('proposed','booked')");
            $waiver_counts['signed'] = (int) $wpdb->get_var("SELECT COUNT(*) FROM $t WHERE waiver_status = 'signed'");
        }
        $biz = obm_get('business_name', get_bloginfo('name'));

        if (isset($_GET['msg']) && $_GET['msg'] === 'booking_added') {
            echo '<div class="notice notice-success"><p>Booking added successfully.</p></div>';
        }
        if (isset($_GET['setup']) && $_GET['setup'] === 'complete') {
            echo '<div class="notice notice-success"><p>Setup complete! Your booking manager is ready.</p></div>';
        }
        ?>
        <div class="wrap obm-wrap">
        <h1><?php echo esc_html($biz); ?></h1>
        <div class="obm-stats">
            <a href="?page=obm-dashboard" class="obm-stat-box"><span class="num"><?php echo array_sum($counts); ?></span><span class="lbl">Total</span></a>
            <a href="?page=obm-dashboard&status=proposed" class="obm-stat-box proposed"><span class="num"><?php echo $counts['proposed']; ?></span><span class="lbl">Proposed</span></a>
            <a href="?page=obm-dashboard&status=booked" class="obm-stat-box booked"><span class="num"><?php echo $counts['booked']; ?></span><span class="lbl">Booked</span></a>
            <a href="?page=obm-dashboard&status=declined" class="obm-stat-box declined"><span class="num"><?php echo $counts['declined']; ?></span><span class="lbl">Declined</span></a>
            <a href="?page=obm-dashboard&status=completed" class="obm-stat-box completed"><span class="num"><?php echo $counts['completed']; ?></span><span class="lbl">Completed</span></a>
            <?php if ($waivers_active): ?>
            <a href="?page=obm-dashboard&waiver=pending" class="obm-stat-box waiver-pending"><span class="num"><?php echo $waiver_counts['pending']; ?></span><span class="lbl">Waiver Pending</span></a>
            <a href="?page=obm-dashboard&waiver=signed" class="obm-stat-box waiver-signed"><span class="num"><?php echo $waiver_counts['signed']; ?></span><span class="lbl">Waiver Signed</span></a>
            <?php endif; ?>
        </div>
        <?php $this->render_calendar(); ?>
        <h2 style="margin-top:20px;">Leads<?php if ($status) echo ' - ' . ucfirst($status); ?><?php if ($waiver_filter) echo ' - Waiver ' . ucfirst($waiver_filter); ?></h2>

        <div class="obm-list-controls" style="display:flex;gap:12px;align-items:center;flex-wrap:wrap;margin-bottom:10px;">
            <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" style="display:flex;gap:6px;align-items:center;">
                <input type="hidden" name="page" value="obm-dashboard">
                <?php if ($status): ?><input type="hidden" name="status" value="<?php echo esc_attr($status); ?>"><?php endif; ?>
                <?php if ($waiver_filter): ?><input type="hidden" name="waiver" value="<?php echo esc_attr($waiver_filter); ?>"><?php endif; ?>
                <input type="hidden" name="orderby" value="<?php echo esc_attr($orderby); ?>">
                <input type="hidden" name="order" value="<?php echo esc_attr($order); ?>">
                <input type="search" name="s" value="<?php echo esc_attr($search); ?>"
                       placeholder="Search name, email or phone&hellip;" style="min-width:260px;">
                <input type="submit" class="button" value="Search">
                <?php if ($search !== ''): ?>
                    <a class="button" href="<?php echo esc_url($this->dash_url(['s' => null])); ?>">Clear</a>
                <?php endif; ?>
            </form>
            <span class="description">
                <?php if ($search !== ''): ?>
                    <strong><?php echo (int) $match_count; ?></strong> match<?php echo $match_count === 1 ? '' : 'es'; ?>
                    for &ldquo;<?php echo esc_html($search); ?>&rdquo;
                <?php else: ?>
                    <strong><?php echo (int) $match_count; ?></strong> lead<?php echo $match_count === 1 ? '' : 's'; ?>
                <?php endif; ?>
            </span>
        </div>

        <table class="wp-list-table widefat fixed striped obm-table">
        <thead><tr>
            <th><?php echo $this->sort_link('name', 'Name'); ?></th>
            <th><?php echo $this->sort_link('booking_date', 'Date'); ?></th>
            <th>Time</th><th>Guests</th><th>Status</th><th>Payment</th>
            <th><?php echo esc_html($staff_label); ?></th>
            <th><?php echo $this->sort_link('date_of_entry', 'Received'); ?></th>
            <th>Actions</th>
        </tr></thead><tbody>
        <?php if (empty($leads)): ?>
            <tr><td colspan="9"><?php echo $search !== '' ? 'No leads match that search.' : 'No leads found.'; ?></td></tr>
        <?php else: foreach ($leads as $l):
            $staff = $l->staff_id ? OBM_DB::get_staff_member($l->staff_id) : null;
            $dup = $l->duplicate_flag ? ' obm-duplicate' : '';
        ?>
            <tr class="obm-lead-row<?php echo $dup; ?>" data-id="<?php echo $l->id; ?>">
            <td>
                <strong><?php echo esc_html($l->name); ?></strong>
                <?php if ($l->duplicate_flag): ?><span class="obm-dup-badge">DUP</span><?php endif; ?>
                <br><small><?php echo esc_html($l->email); ?> | <?php echo esc_html($l->phone); ?></small>
            </td>
            <td><?php
                // Flag unusable dates instead of printing a bare 0000-00-00.
                $rd = $l->requested_date;
                if (!$rd || $rd === '0000-00-00') {
                    echo '<span style="color:#d63638;font-weight:600;">No date set</span>';
                } else {
                    echo esc_html($rd);
                }
            ?>
                <?php if ($l->backup_date && $l->backup_date !== '0000-00-00'): ?><br><small>Alt: <?php echo esc_html($l->backup_date); ?></small><?php endif; ?>
            </td>
            <td><?php echo $l->start_time ? esc_html($l->start_time) : '-'; ?></td>
            <td><?php echo intval($l->guests); ?><?php if ($l->guests_under_6): ?> <small>(<?php echo intval($l->guests_under_6); ?> &lt;6)</small><?php endif; ?></td>
            <td><span class="obm-status obm-status-<?php echo esc_attr($l->status); ?>"><?php echo esc_html(ucfirst($l->status)); ?></span></td>
            <td><span class="obm-pay obm-pay-<?php echo esc_attr($l->payment_status); ?>"><?php echo esc_html(ucfirst($l->payment_status ?: 'none')); ?></span></td>
            <td><?php echo $staff ? esc_html($staff->name) : '-'; ?></td>
            <td><?php
                // created_at is stored UTC; render in the site's timezone.
                echo $l->created_at
                    ? esc_html(get_date_from_gmt($l->created_at, 'M j, Y'))
                        . '<br><small>' . esc_html(get_date_from_gmt($l->created_at, 'g:i a')) . '</small>'
                    : '-';
            ?></td>
            <td><button class="button obm-expand-btn" data-id="<?php echo $l->id; ?>">Details</button></td>
            </tr>
            <tr class="obm-detail-row" id="obm-detail-<?php echo $l->id; ?>" style="display:none;">
            <td colspan="9"><div class="obm-detail-panel">
                <div class="obm-detail-grid">
                <div class="obm-detail-info">
                    <p><strong>Message:</strong> <?php echo esc_html($l->message); ?></p>
                    <p><strong>Submitted:</strong> <?php echo $l->created_at; ?></p>
                    <?php if ($l->backup_date && $l->backup_date !== $l->requested_date): ?>
                    <p><strong>Backup Date:</strong> <?php echo esc_html($l->backup_date); ?>
                    <button class="button button-small obm-use-backup" data-id="<?php echo $l->id; ?>">Use Backup Date</button></p>
                    <?php endif; ?>
                </div>
                <div class="obm-detail-actions">
                    <label>Requested Date: <input type="date" class="obm-requested-date" data-id="<?php echo $l->id; ?>" value="<?php echo esc_attr($l->requested_date); ?>"></label>
                    <label>Start Time: <input type="time" class="obm-start-time" data-id="<?php echo $l->id; ?>" value="<?php echo esc_attr($l->start_time); ?>"></label>
                    <label>Duration: <select class="obm-duration" data-id="<?php echo $l->id; ?>">
                        <option value="">Select</option>
                        <?php foreach ($durations as $d): ?>
                        <option value="<?php echo esc_attr($d); ?>" <?php selected($l->service_duration, $d); ?>><?php echo esc_html($d); ?></option>
                        <?php endforeach; ?>
                    </select></label>
                    <label><?php echo esc_html($staff_label); ?>: <select class="obm-staff" data-id="<?php echo $l->id; ?>">
                        <option value="0">Unassigned</option>
                        <?php foreach ($staff_list as $s): ?>
                        <option value="<?php echo $s->id; ?>" <?php selected($l->staff_id, $s->id); ?>><?php echo esc_html($s->name); ?></option>
                        <?php endforeach; ?>
                    </select></label>
                    <label>Payment: <select class="obm-payment" data-id="<?php echo $l->id; ?>">
                        <?php foreach (['none', 'deposit', 'full'] as $ps): ?>
                        <option value="<?php echo $ps; ?>" <?php selected($l->payment_status, $ps); ?>><?php echo ucfirst($ps); ?></option>
                        <?php endforeach; ?>
                    </select></label>
                    <?php if ($l->status === 'proposed'): ?>
                    <div class="obm-btn-group">
                    <button class="obm-action-btn obm-btn-book" data-id="<?php echo $l->id; ?>" data-action="book">Book</button>
                    <button class="obm-action-btn obm-btn-decline" data-id="<?php echo $l->id; ?>" data-action="decline">Decline</button>
                    </div>
                    <?php elseif ($l->status === 'booked'): ?>
                    <div class="obm-btn-group">
                    <button class="obm-action-btn obm-btn-complete" data-id="<?php echo $l->id; ?>" data-action="complete">Completed</button>
                    <button class="obm-action-btn obm-btn-decline" data-id="<?php echo $l->id; ?>" data-action="decline">Cancel</button>
                    </div>
                    <?php endif; ?>
                    <?php if (class_exists('OBM_Integration_Waivers') && OBM_Integrations::get_instance()->is_active('waivers')): ?>
                    <div class="obm-btn-group" style="margin-top:8px;">
                        <?php
                        $waiver_status = isset($l->waiver_status) ? $l->waiver_status : '';
                        if ($waiver_status === 'signed'): ?>
                            <span style="color:green;font-weight:600;">Waiver Signed</span>
                            <a href="<?php echo admin_url('admin-ajax.php?action=obm_download_waiver&lead_id=' . $l->id); ?>" target="_blank" class="button button-small" style="margin-left:5px;">Download PDF</a>
                        <?php else: ?>
                            <button class="button obm-send-waiver" data-id="<?php echo $l->id; ?>">Send Waiver</button>
                            <?php if ($waiver_status === 'pending'): ?>
                            <span style="color:#d63638;font-size:12px;margin-left:5px;">Sent — awaiting signature</span>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                    <?php if (class_exists('OBM_Integration_Reviews') && OBM_Integrations::get_instance()->is_active('reviews') && $l->status === 'completed'): ?>
                    <div class="obm-btn-group" style="margin-top:8px;">
                        <button class="button obm-send-review" data-id="<?php echo $l->id; ?>">Send Review Request</button>
                    </div>
                    <?php endif; ?>
                    <?php if (class_exists('OBM_Integration_Portal') && OBM_Integrations::get_instance()->is_active('portal')): ?>
                    <div class="obm-btn-group" style="margin-top:8px;">
                        <button class="button obm-send-portal" data-id="<?php echo $l->id; ?>">Send Portal Link</button>
                        <?php if (!empty($l->portal_token)): ?>
                        <a href="<?php echo esc_url(home_url('/my-booking/' . $l->portal_token)); ?>" target="_blank" class="button" style="font-size:12px;">View Portal</a>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                    <?php if (class_exists('OBM_Integration_Stripe') && OBM_Integrations::get_instance()->is_active('stripe')): ?>
                    <?php
                        $payments = OBM_Integration_Stripe::get_instance()->get_payments($l->id);
                        $deposit_paid = 0;
                        $balance_paid = 0;
                        $has_pending_deposit = false;
                        $has_pending_balance = false;
                        foreach ($payments as $pay) {
                            if ($pay->type === 'deposit' && $pay->status === 'paid' && !$pay->refunded) $deposit_paid += $pay->amount;
                            if ($pay->type === 'balance' && $pay->status === 'paid' && !$pay->refunded) $balance_paid += $pay->amount;
                            if ($pay->type === 'deposit' && $pay->status === 'pending') $has_pending_deposit = true;
                            if ($pay->type === 'balance' && $pay->status === 'pending') $has_pending_balance = true;
                            if ($pay->type === 'full' && $pay->status === 'paid' && !$pay->refunded) { $deposit_paid = $pay->amount; $balance_paid = $pay->amount; }
                        }
                        $default_deposit = get_option('obm_stripe_deposit_amount', 50);
                    ?>
                    <div style="margin-top:10px;padding-top:10px;border-top:1px solid #ddd;">
                        <strong>Payments</strong>

                        <!-- Deposit -->
                        <div style="margin-top:6px;padding:8px;background:#f9f9f9;border-radius:6px;">
                            <div style="display:flex;justify-content:space-between;align-items:center;">
                                <strong style="font-size:13px;">Deposit</strong>
                                <?php if ($deposit_paid > 0): ?>
                                <span style="color:green;font-weight:600;font-size:13px;">Paid — $<?php echo number_format($deposit_paid, 2); ?></span>
                                <?php elseif ($has_pending_deposit): ?>
                                <span style="color:#d63638;font-size:12px;">Invoice sent — awaiting payment</span>
                                <?php endif; ?>
                            </div>
                            <?php if ($deposit_paid == 0): ?>
                            <div style="display:flex;gap:6px;align-items:center;margin-top:4px;">
                                $<input type="number" class="obm-invoice-amount" data-id="<?php echo $l->id; ?>" value="<?php echo esc_attr($default_deposit); ?>" step="0.01" min="0" style="width:90px;">
                                <button class="button obm-send-invoice" data-id="<?php echo $l->id; ?>" data-type="deposit">Send Deposit Invoice</button>
                            </div>
                            <?php endif; ?>
                        </div>

                        <!-- Balance -->
                        <div style="margin-top:6px;padding:8px;background:#f9f9f9;border-radius:6px;">
                            <div style="display:flex;justify-content:space-between;align-items:center;">
                                <strong style="font-size:13px;">Balance</strong>
                                <?php if ($balance_paid > 0): ?>
                                <span style="color:green;font-weight:600;font-size:13px;">Paid — $<?php echo number_format($balance_paid, 2); ?></span>
                                <?php elseif ($has_pending_balance): ?>
                                <span style="color:#d63638;font-size:12px;">Invoice sent — awaiting payment</span>
                                <?php endif; ?>
                            </div>
                            <?php if ($balance_paid == 0): ?>
                            <div style="display:flex;gap:6px;align-items:center;margin-top:4px;">
                                $<input type="number" class="obm-balance-amount" data-id="<?php echo $l->id; ?>" value="" step="0.01" min="0" style="width:90px;" placeholder="Balance due">
                                <button class="button obm-send-invoice" data-id="<?php echo $l->id; ?>" data-type="balance">Send Balance Invoice</button>
                            </div>
                            <?php if ($deposit_paid > 0): ?>
                            <p style="margin:4px 0 0;font-size:11px;color:#666;">Deposit of $<?php echo number_format($deposit_paid, 2); ?> already received. The balance invoice will show the deposit paid.</p>
                            <?php endif; ?>
                            <?php endif; ?>
                        </div>

                        <!-- Payment History -->
                        <?php if (!empty($payments)): ?>
                        <div style="margin-top:8px;font-size:12px;color:#666;">
                            <strong>History</strong>
                            <?php foreach ($payments as $pay): ?>
                            <div style="display:flex;justify-content:space-between;padding:3px 0;border-bottom:1px solid #eee;">
                                <span><?php echo ucfirst($pay->type); ?> — $<?php echo number_format($pay->amount, 2); ?></span>
                                <span style="color:<?php echo $pay->status === 'paid' ? 'green' : ($pay->status === 'refunded' ? '#d63638' : '#999'); ?>;">
                                    <?php echo ucfirst($pay->status); ?>
                                    <?php if ($pay->status === 'paid' && !$pay->refunded): ?>
                                    <button class="button button-small obm-refund" data-id="<?php echo $l->id; ?>" data-payment="<?php echo $pay->id; ?>" style="margin-left:5px;font-size:11px;">Refund</button>
                                    <?php endif; ?>
                                </span>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                </div>
                <div class="obm-detail-notes">
                    <?php if (class_exists('OBM_Integration_Emails') && OBM_Integrations::get_instance()->is_active('emails')): ?>
                    <div style="margin-bottom:12px;">
                        <strong>Send Email:</strong>
                        <div style="display:flex;gap:6px;margin-top:4px;">
                        <select class="obm-email-template" data-id="<?php echo $l->id; ?>">
                            <option value="">Select template...</option>
                            <?php
                            $email_templates = OBM_Integration_Emails::get_instance()->get_templates();
                            foreach ($email_templates as $et):
                                if ($et->active): ?>
                            <option value="<?php echo esc_attr($et->slug); ?>"><?php echo esc_html($et->name); ?></option>
                            <?php endif; endforeach; ?>
                            <?php if (class_exists('OBM_Integration_Reviews') && OBM_Integrations::get_instance()->is_active('reviews')): ?>
                            <option value="review_request">Review Request</option>
                            <?php endif; ?>
                        </select>
                        <button class="button obm-send-email" data-id="<?php echo $l->id; ?>">Send</button>
                        </div>
                        <?php
                        $email_log = OBM_Integration_Emails::get_instance()->get_log($l->id);
                        if (!empty($email_log)): ?>
                        <div style="margin-top:6px;font-size:12px;color:#666;">
                            <strong>Email History:</strong>
                            <?php foreach (array_slice($email_log, 0, 5) as $log_entry): ?>
                            <div><?php echo esc_html($log_entry->subject); ?> — <span style="color:<?php echo $log_entry->status === 'sent' ? 'green' : 'red'; ?>;"><?php echo esc_html($log_entry->status); ?></span> — <?php echo esc_html($log_entry->sent_at); ?></div>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                    <?php if (class_exists('OBM_Integration_SMS') && OBM_Integrations::get_instance()->is_active('sms') && !empty($l->phone)): ?>
                    <div style="margin-bottom:12px;">
                        <strong>Send SMS:</strong>
                        <div style="display:flex;gap:6px;margin-top:4px;">
                        <input type="text" class="obm-sms-message" data-id="<?php echo $l->id; ?>" placeholder="Type message..." style="flex:1;padding:4px 8px;">
                        <button class="button obm-send-sms" data-id="<?php echo $l->id; ?>">Send</button>
                        </div>
                        <?php
                        $sms_log = OBM_Integration_SMS::get_instance()->get_log($l->id);
                        if (!empty($sms_log)): ?>
                        <div style="margin-top:6px;font-size:12px;color:#666;">
                            <strong>SMS History:</strong>
                            <?php foreach (array_slice($sms_log, 0, 5) as $slog): ?>
                            <div style="padding:2px 0;border-bottom:1px solid #eee;">
                                <?php echo esc_html(substr($slog->message, 0, 80)); ?><?php echo strlen($slog->message) > 80 ? '...' : ''; ?>
                                — <span style="color:<?php echo $slog->status === 'sent' ? 'green' : 'red'; ?>;"><?php echo esc_html($slog->status); ?></span>
                                — <?php echo esc_html($slog->sent_at); ?>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                    <label><strong>Notes:</strong>
                    <textarea class="obm-notes" data-id="<?php echo $l->id; ?>"><?php echo esc_textarea($l->notes); ?></textarea></label>
                    <button class="button obm-save-notes" data-id="<?php echo $l->id; ?>">Save Notes</button>
                </div>
                </div>
            </div></td></tr>
        <?php endforeach; endif; ?>
        </tbody></table></div>
        <?php
    }
}
