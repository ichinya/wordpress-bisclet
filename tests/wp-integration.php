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
    check(Bisclet_Journal::page($d['consent_id'], 1) === array(), 'empty journal page before first decision');
    $queries = $wpdb->num_queries;
    check(Bisclet_Journal::page($d['consent_id'], 1) === array() && $queries === $wpdb->num_queries, 'repeated journal read uses the object cache');
    $response = Bisclet_Journal::record($r);
    check($response instanceof WP_REST_Response && $response->get_data()['recorded'], 'decision committed and acknowledged');
    check(array_column(Bisclet_Journal::page($d['consent_id'], 1), 'event_id') === array($d['event_id']), 'new decision invalidates a cached empty journal page');
    $replay = Bisclet_Journal::record($r); check($replay->get_data() === $response->get_data(), 'idempotent replay keeps original expiry');
    check((int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}bisclet_events") === 1, 'replay creates one row');
    // Simulate the 0.1.0 schema with an existing decision and its original hash.
    check($wpdb->query("ALTER TABLE {$wpdb->prefix}bisclet_events DROP COLUMN decision_timestamp") !== false, 'created old schema fixture');
    Bisclet_Journal::install();
    $legacy = Bisclet_Journal::page($d['consent_id'], 1);
    check(count($legacy) === 1 && property_exists($legacy[0], 'decision_timestamp') && $legacy[0]->decision_timestamp === null, 'upgrade preserves old events without inventing a browser time');
    check(Bisclet_Journal::record($r)->get_data() === $response->get_data(), 'pre-upgrade event retains its idempotent receipt');
    $later = decision(); $later['decided_at'] = '2026-09-14T12:01:00.200Z';
    $earlier = $later; $earlier['event_id'] = wp_generate_uuid4(); $earlier['action'] = 'deny';
    $earlier['categories']['analytics'] = false; $earlier['decided_at'] = '2026-09-14T12:01:00.100Z';
    check(Bisclet_Journal::record(request($later)) instanceof WP_REST_Response && Bisclet_Journal::record(request($earlier)) instanceof WP_REST_Response, 'record newer decision before a delayed refusal');
    $ordered = Bisclet_Journal::page($later['consent_id'], 1);
    check(array_column($ordered, 'event_id') === array($later['event_id'], $earlier['event_id']) && $ordered[0]->decision_timestamp === '2026-09-14 12:01:00.200', 'journal uses the original millisecond decision order');
    $edited = $earlier; $edited['decided_at'] = $later['decided_at'];
    check(is_wp_error(Bisclet_Journal::record(request($edited))), 'replay cannot change the browser decision time');
    $invalid_time = $earlier; $invalid_time['decided_at'] = '2026-02-30T12:01:00.100Z';
    check(is_wp_error(Bisclet_Journal::validate($invalid_time)), 'impossible browser dates are rejected');
    $bad = $d; $bad['categories']['analytics'] = false; check(is_wp_error(Bisclet_Journal::record(request($bad))), 'event ID collision cannot change payload');
    $stale = decision(); $settings['notice_revision'] = '2'; check(is_wp_error(Bisclet_Journal::record(request($stale))), 'stale conditions refused');
    $c = Bisclet::conditions(); $semantic = Bisclet::consent_revision($c); $snapshot = Bisclet::revision($c);
    $settings['text'] .= ' Typo fixed.'; $new = Bisclet::conditions();
    check(Bisclet::revision($new) !== $snapshot && Bisclet::consent_revision($new) === $semantic, 'cosmetic edit changes evidence, preserves existing choice');
    $settings['track_links'] = true; check(Bisclet::consent_revision(Bisclet::conditions()) !== $semantic, 'service configuration invalidates choice');
    $bad = decision(); $bad['categories']['marketing'] = true; check(is_wp_error(Bisclet_Journal::record(request($bad))), 'unused marketing category rejected');
    $settings['policy_text'] = '';
    check(Bisclet_Journal::record(request(decision())) instanceof WP_REST_Response, 'analytics can be granted without policy documents');
    $ads_filter = static function (array $services): array {
        $services['ads'] = array('id' => 'ads', 'name' => 'Ads', 'category' => 'marketing', 'purpose' => 'Ads', 'revision' => '1', 'stop' => 'reload');
        return $services;
    };
    add_filter('bisclet_services', $ads_filter);
    $mkt = decision(); $mkt['categories']['analytics'] = false; $mkt['categories']['marketing'] = true; $mkt['revision'] = Bisclet::revision(Bisclet::conditions());
    check(is_wp_error(Bisclet_Journal::record(request($mkt))), 'missing document still blocks marketing grants');
    remove_filter('bisclet_services', $ads_filter);
    $settings['counter'] = ''; $settings['other_analytics'] = true;
    check(isset(Bisclet::services()['analytics']) && Bisclet_Journal::record(request(decision())) instanceof WP_REST_Response, 'other analytics toggle works without Metrica counter');
    $settings['counter'] = '12345678'; $settings['other_analytics'] = false;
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
    $sanitized = Bisclet_Admin::sanitize(array('counter' => '001', 'days' => 999999, 'policy_url' => 'javascript:alert(1)', 'other_analytics' => '1'));
    check($sanitized['counter'] === $settings['counter'] && $sanitized['days'] === 730 && $sanitized['policy_url'] === '' && $sanitized['other_analytics'] === true, 'settings sanitized and invalid counter preserved');
    check(Bisclet_Admin::sanitize(array('counter' => ''))['other_analytics'] === false, 'unchecked other analytics clears cleanly on services tab');
    check(!Bisclet::config()['metricaNotice'], 'Metrica requires a choice by default');
    $prior = Bisclet::conditions();
    $settings = Bisclet_Admin::sanitize(array('counter' => $settings['counter'], 'metrica_notice' => '1', 'track_links' => '1'));
    check(Bisclet::config()['metricaNotice'], 'the administrator can enable the Metrica notice');
    check(Bisclet::consent_revision($prior) === Bisclet::consent_revision(Bisclet::conditions()), 'notice mode preserves existing choices');
    check(Bisclet_Admin::sanitize(array('days' => 60))['metrica_notice'], 'editing the banner preserves notice mode');
    check(!Bisclet_Admin::sanitize(array('counter' => $settings['counter']))['metrica_notice'], 'unchecking notice mode restores the standard banner');
    $settings['other_analytics'] = true;
    check(!Bisclet::config()['metricaNotice'], 'other analytics prevent automatic startup');
    $wpdb->query("UPDATE {$wpdb->prefix}bisclet_events SET server_timestamp='2000-01-01 00:00:00'");
    $wpdb->query("UPDATE {$wpdb->prefix}bisclet_conditions SET created_at='2000-01-01 00:00:00'");
    check(count(Bisclet_Journal::page($d['consent_id'], 1)) === 1, 'journal page populated before retention cleanup');
    Bisclet_Journal::cleanup();
    check(Bisclet_Journal::page($d['consent_id'], 1) === array(), 'retention cleanup invalidates cached journal pages');
    check((int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}bisclet_events") === 0, 'retention deletes expired decisions');
    check((int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}bisclet_conditions") === 0, 'retention removes unreferenced old snapshots');
    echo "OK $checks integration checks\n";
} finally {
    $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}bisclet_events"); $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}bisclet_conditions");
    $wpdb->prefix = $prefix; remove_filter('pre_option_bisclet_settings', $filter);
    if ($schema === false) { delete_option('bisclet_schema'); } else { update_option('bisclet_schema', $schema); }
}
