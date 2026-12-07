<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = getenv('BISCLET_WP_ROOT');
if (!$root || !is_file($root . '/wp-load.php')) { fwrite(STDERR, "Set BISCLET_WP_ROOT.\n"); exit(1); }
require $root . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';
if (in_array('--activate', $argv, true) && !is_plugin_active('bisclet/bisclet.php')) {
    $result = activate_plugin('bisclet/bisclet.php');
    if (is_wp_error($result)) { throw new RuntimeException($result->get_error_message()); }
}
if (!is_plugin_active('bisclet/bisclet.php')) { throw new RuntimeException('Plugin is inactive. Pass --activate to activate it locally.'); }
if (!class_exists('Bisclet')) { throw new RuntimeException('Plugin class missing.'); }
$admins = get_users(array('role' => 'administrator', 'number' => 1, 'fields' => 'ID'));
if (!$admins) { throw new RuntimeException('No local administrator for read-only render checks.'); }
$previous = get_current_user_id(); wp_set_current_user((int) $admins[0]);
try {
    foreach (array('banner', 'services', 'journal') as $tab) {
        $_GET['tab'] = $tab; ob_start(); Bisclet_Admin::page(); $html = ob_get_clean();
        if (strlen($html) < 500 || strpos($html, esc_html__('Bisclet', 'bisclet')) === false) { throw new RuntimeException('Admin page failed: ' . $tab); }
        if ($tab === 'banner' && (!preg_match('/[?&]bisclet_preview=([a-z0-9]+)/i', $html, $match) || !wp_verify_nonce($match[1], 'bisclet_preview'))) {
            throw new RuntimeException('Administrator preview link is missing its session nonce.');
        }
        echo "PASS admin render: $tab\n";
    }
    $_GET['consent_id'] = array('invalid');
    ob_start(); Bisclet_Admin::page(); $html = ob_get_clean();
    if (!str_contains($html, esc_html__('Enter a consent ID from the journal.', 'bisclet')) || str_contains($html, 'bisclet_export')) {
        throw new RuntimeException('Malformed journal filter must show a validation message and omit the export link.');
    }
    echo "PASS signed preview link and invalid journal filter\n";
    echo 'PASS active plugin; managed services: ' . count(Bisclet::services()) . "\n";
} finally { wp_set_current_user($previous); unset($_GET['tab'], $_GET['consent_id']); }
if (in_array('--deactivate', $argv, true)) {
    deactivate_plugins('bisclet/bisclet.php');
    echo "PASS plugin returned to inactive state\n";
}
