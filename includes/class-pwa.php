<?php
class OBM_PWA {
    private static $instance = null;
    public static function get_instance() {
        if (null === self::$instance) self::$instance = new self();
        return self::$instance;
    }
    private function __construct() {
        add_action('init', [$this, 'rewrite_rules'], 1);
        add_action('template_redirect', [$this, 'serve_app']);
        add_filter('query_vars', [$this, 'query_vars']);
    }

    public function rewrite_rules() {
        add_rewrite_rule('^booking-app/manifest\.json$', 'index.php?obm_app=manifest', 'top');
        add_rewrite_rule('^booking-app/sw\.js$', 'index.php?obm_app=sw', 'top');
        add_rewrite_rule('^booking-app/icon-(\d+)\.png$', 'index.php?obm_app=icon&obm_icon_size=$matches[1]', 'top');
        add_rewrite_rule('^booking-app/?$', 'index.php?obm_app=1', 'top');
    }

    public function query_vars($vars) {
        $vars[] = 'obm_app';
        $vars[] = 'obm_icon_size';
        return $vars;
    }

    public function serve_app() {
        $kind = get_query_var('obm_app');
        if (!$kind) return;

        // Public endpoints (no auth required for PWA chrome)
        if ($kind === 'manifest') {
            include OBM_PLUGIN_DIR . 'app/manifest.php';
            exit;
        }
        if ($kind === 'sw') {
            $this->serve_sw();
            exit;
        }
        if ($kind === 'icon') {
            $this->serve_icon((int) get_query_var('obm_icon_size'));
            exit;
        }

        // Authenticated app shell
        if (!is_user_logged_in()) {
            wp_redirect(wp_login_url(home_url('/booking-app/')));
            exit;
        }
        if (!current_user_can('obm_manage_bookings')) {
            wp_die('Access denied.');
        }
        $nonce = wp_create_nonce('wp_rest');
        $api = rest_url('obm/v1/');
        $user = wp_get_current_user()->display_name;
        $brand_color = obm_get('brand_color', '#2c5f2d');
        $biz_name = obm_get('business_name', get_bloginfo('name'));
        $staff_label = obm_get('staff_label', 'Staff');
        $duration_opts = array_map('trim', explode(',', obm_get('duration_options', '')));
        include OBM_PLUGIN_DIR . 'app/index.php';
        exit;
    }

    private function serve_sw() {
        $sw_path = OBM_PLUGIN_DIR . 'app/sw.js';
        header('Content-Type: application/javascript; charset=UTF-8');
        header('Service-Worker-Allowed: /booking-app/');
        header('Cache-Control: no-cache');
        if (file_exists($sw_path)) {
            readfile($sw_path);
        } else {
            // Minimal no-op SW so registration succeeds even if file is absent
            echo "self.addEventListener('install',e=>self.skipWaiting());self.addEventListener('activate',e=>self.clients.claim());";
        }
    }

    private function serve_icon($size) {
        $size = max(16, min(1024, $size ?: 192));
        header('Content-Type: image/png');
        header('Cache-Control: public, max-age=86400');
        // Prefer the site icon if configured
        $site_icon = get_site_icon_url($size);
        if ($site_icon) {
            $attachment_id = (int) get_option('site_icon');
            if ($attachment_id) {
                $file = get_attached_file($attachment_id);
                if ($file && file_exists($file)) {
                    readfile($file);
                    return;
                }
            }
        }
        // Generate a brand-colored square via GD
        if (function_exists('imagecreatetruecolor')) {
            $brand = obm_get('brand_color', '#2c5f2d');
            $r = hexdec(substr($brand, 1, 2));
            $g = hexdec(substr($brand, 3, 2));
            $b = hexdec(substr($brand, 5, 2));
            $im = imagecreatetruecolor($size, $size);
            $bg = imagecolorallocate($im, $r, $g, $b);
            imagefilledrectangle($im, 0, 0, $size, $size, $bg);
            imagepng($im);
            imagedestroy($im);
            return;
        }
        // Last resort: 1×1 transparent PNG (PWA install will warn but page works)
        echo base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkAAIAAAoAAv/lxKUAAAAASUVORK5CYII=');
    }

    public static function activate() {
        $pwa = self::get_instance();
        $pwa->rewrite_rules();
        flush_rewrite_rules();
    }

    public static function maybe_flush_rules() {
        if (get_option('obm_pwa_rules_version') !== OBM_VERSION) {
            self::get_instance()->rewrite_rules();
            flush_rewrite_rules();
            update_option('obm_pwa_rules_version', OBM_VERSION);
        }
    }
}
