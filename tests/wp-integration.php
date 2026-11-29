<?php
// Run only against an explicitly selected local WordPress database.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = getenv('BISCLET_WP_ROOT');
if (!$root || !is_file($root . '/wp-load.php')) { fwrite(STDERR, "Set BISCLET_WP_ROOT to a local WordPress installation.\n"); exit(1); }
require $root . '/wp-load.php';
if (!defined('BISCLET_VERSION')) { require dirname(__DIR__) . '/bisclet.php'; }
global $wpdb;
$prefix = $wpdb->prefix; $schema = get_option('bisclet_schema');
$wpdb->prefix = $prefix . 'bct_' . substr(str_replace('-', '', wp_generate_uuid4()), 0, 8) . '_';
$settings = array_merge(Bisclet::defaults(), array('counter' => '12345678', 'policy_url' => 'https://example.test/policy', 'consent_url' => 'https://example.test/consent', 'policy_text' => 'Test policy', 'consent_text' => 'Test consent'));
$filter = static function () use (&$settings) { return $settings; };
add_filter('pre_option_bisclet_settings', $filter);
$checks = 0; $ids = array();
function check($condition, $message) { global $checks; if (!$condition) { throw new RuntimeException($message); } $checks++; echo "PASS $message\n"; }
function request(array $data, string $origin = ''): WP_REST_Request {
    $r = new WP_REST_Request('POST', '/bisclet/v1/decision');
    $r->set_header('Origin', $origin ?: home_url()); $r->set_header('Content-Type', 'application/json'); $r->set_body(wp_json_encode($data)); return $r;
}
function decision(): array {
    return array('event_id' => wp_generate_uuid4(), 'consent_id' => wp_generate_uuid4(), 'revision' => Bisclet::revision(Bisclet::conditions()), 'locale' => get_locale(), 'action' => 'accept', 'categories' => array('necessary' => true, 'analytics' => true, 'marketing' => false));
}
try {
    Bisclet_Journal::install();
    $d = decision(); $r = request($d);
    check(Bisclet_Journal::permission($r) === true, 'same-origin JSON accepted');
    check(is_wp_error(Bisclet_Journal::permission(request($d, 'https://evil.test'))), 'foreign origin rejected');
    $missing = request($d); $missing->set_header('Origin', '');
    check(is_wp_error(Bisclet_Journal::permission($missing)), 'missing origin rejected');
    $bad = $d; $bad['categories']['analytics'] = 'true'; check(is_wp_error(Bisclet_Journal::validate($bad)), 'string boolean rejected');
    $bad = $d; $bad['action'] = 'deny'; check(is_wp_error(Bisclet_Journal::validate($bad)), 'contradictory denial rejected');
    $bad = $d; $bad['categories']['other'] = true; check(is_wp_error(Bisclet_Journal::validate($bad)), 'extra category rejected');
    $response = Bisclet_Journal::record($r);
    check($response instanceof WP_REST_Response && $response->get_data()['recorded'], 'decision committed and acknowledged');
    $replay = Bisclet_Journal::record($r); check($replay->get_data() === $response->get_data(), 'idempotent replay keeps original expiry');
    check((int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}bisclet_events") === 1, 'replay creates one row');
    $bad = $d; $bad['categories']['analytics'] = false; check(is_wp_error(Bisclet_Journal::record(request($bad))), 'event ID collision cannot change payload');
    $stale = decision(); $settings['notice_revision'] = '2'; check(is_wp_error(Bisclet_Journal::record(request($stale))), 'stale conditions refused');
    $c = Bisclet::conditions(); $semantic = Bisclet::consent_revision($c); $snapshot = Bisclet::revision($c);
    $settings['text'] .= ' Typo fixed.'; $new = Bisclet::conditions();
    check(Bisclet::revision($new) !== $snapshot && Bisclet::consent_revision($new) === $semantic, 'cosmetic edit changes evidence, preserves existing choice');
    $settings['track_links'] = true; check(Bisclet::consent_revision(Bisclet::conditions()) !== $semantic, 'service configuration invalidates choice');
    $bad = decision(); $bad['categories']['marketing'] = true; check(is_wp_error(Bisclet_Journal::record(request($bad))), 'unused marketing category rejected');
    $settings['policy_text'] = ''; check(is_wp_error(Bisclet_Journal::record(request(decision()))), 'missing document blocks grants');
    $deny = decision(); $deny['action'] = 'deny'; $deny['categories']['analytics'] = false;
    check(Bisclet_Journal::record(request($deny)) instanceof WP_REST_Response, 'denial records without documents');
    $settings['policy_text'] = 'Restored policy';
    $fail_insert = static function ($sql) use ($wpdb) { return str_starts_with($sql, 'INSERT INTO `' . $wpdb->prefix . 'bisclet_events`') ? 'INSERT INTO bisclet_nonexistent_table (x) VALUES (1)' : $sql; };
    add_filter('query', $fail_insert); $old_errors = $wpdb->suppress_errors(true);
    $failed = Bisclet_Journal::record(request(decision())); $wpdb->suppress_errors($old_errors); remove_filter('query', $fail_insert);
    check(is_wp_error($failed) && $failed->get_error_code() === 'bisclet_journal', 'database failure never acknowledges a grant');
    $snap = $wpdb->get_var($wpdb->prepare("SELECT snapshot FROM {$wpdb->prefix}bisclet_conditions WHERE revision=%s", $d['revision']));
    check(json_decode($snap, true)['consent_text'] === 'Test consent', 'immutable full document snapshot retained');
    check(Bisclet_Admin::csv_cell('=HYPERLINK("x")')[0] === "'", 'CSV formula injection escaped');
    $sanitized = Bisclet_Admin::sanitize(array('counter' => '001', 'days' => 999999, 'policy_url' => 'javascript:alert(1)'));
    check($sanitized['counter'] === $settings['counter'] && $sanitized['days'] === 730 && $sanitized['policy_url'] === '', 'settings sanitized and invalid counter preserved');
    $wpdb->query("UPDATE {$wpdb->prefix}bisclet_events SET server_timestamp='2000-01-01 00:00:00'");
    $wpdb->query("UPDATE {$wpdb->prefix}bisclet_conditions SET created_at='2000-01-01 00:00:00'");
    Bisclet_Journal::cleanup();
    check((int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}bisclet_events") === 0, 'retention deletes expired decisions');
    check((int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}bisclet_conditions") === 0, 'retention removes unreferenced old snapshots');
    echo "OK $checks integration checks\n";
} finally {
    $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}bisclet_events"); $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}bisclet_conditions");
    $wpdb->prefix = $prefix; remove_filter('pre_option_bisclet_settings', $filter);
    if ($schema === false) { delete_option('bisclet_schema'); } else { update_option('bisclet_schema', $schema); }
}
