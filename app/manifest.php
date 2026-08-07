<?php
// Direct access disallowed — manifest is served via PWA rewrite at /booking-app/manifest.json
if (!defined('ABSPATH')) {
    http_response_code(404);
    exit;
}
header('Content-Type: application/json');
$biz = obm_get('business_name', get_bloginfo('name'));
$color = obm_get('brand_color', '#2c5f2d');
$icon_192 = get_site_icon_url(192) ?: (OBM_PLUGIN_URL . 'app/icon.php?size=192');
$icon_512 = get_site_icon_url(512) ?: (OBM_PLUGIN_URL . 'app/icon.php?size=512');
echo json_encode([
    'name' => $biz . ' Bookings',
    'short_name' => 'Bookings',
    'start_url' => '/booking-app/',
    'scope' => '/booking-app/',
    'display' => 'standalone',
    'background_color' => '#1a1a2e',
    'theme_color' => $color,
    'orientation' => 'portrait',
    'icons' => [
        ['src' => $icon_192, 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any maskable'],
        ['src' => $icon_512, 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any maskable'],
    ]
]);
