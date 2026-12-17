<?php
defined('ABSPATH') || exit;

final class Bisclet_Journal {
    public static function install(): void {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $collate = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE {$wpdb->prefix}bisclet_conditions (
            revision char(64) NOT NULL,
            created_at datetime NOT NULL,
            snapshot longtext NOT NULL,
            PRIMARY KEY  (revision)
        ) $collate;");
        dbDelta("CREATE TABLE {$wpdb->prefix}bisclet_events (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            event_id char(36) NOT NULL,
            consent_id char(36) NOT NULL,
            server_timestamp datetime NOT NULL,
            decision_timestamp char(23) DEFAULT NULL,
            action varchar(10) NOT NULL,
            categories varchar(100) NOT NULL,
            revision char(64) NOT NULL,
            services_revision char(64) NOT NULL,
            notice_revision varchar(100) NOT NULL,
            policy_revision varchar(100) NOT NULL,
            locale varchar(20) NOT NULL,
            payload_hash char(64) NOT NULL,
            expires_at bigint(20) unsigned NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY event_id (event_id),
            KEY consent_id (consent_id),
            KEY server_timestamp (server_timestamp),
            KEY revision (revision)
        ) $collate;");
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Verify the installed custom schema immediately after dbDelta.
        $conditions_table = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->prefix . 'bisclet_conditions')));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Only mark the migration complete once its column exists in the database.
        $timestamp_column = $wpdb->get_var($wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', $wpdb->prefix . 'bisclet_events', $wpdb->esc_like('decision_timestamp')));
        if ($conditions_table && $timestamp_column) {
            wp_cache_set_last_changed('bisclet_journal');
            update_option('bisclet_schema', BISCLET_VERSION, false);
        }
    }

    public static function routes(): void {
        register_rest_route('bisclet/v1', '/decision', array(
            'methods' => 'POST', 'callback' => array(__CLASS__, 'record'),
            // Public write-only route, including visitors without a WP session.
            'permission_callback' => array(__CLASS__, 'permission'),
        ));
    }

    public static function permission(WP_REST_Request $request) {
        $origin = $request->get_header('origin');
        $site = wp_parse_url(home_url('/'));
        $incoming = wp_parse_url($origin);
        if (!$incoming || !isset($incoming['scheme'], $incoming['host']) || isset($incoming['user'], $incoming['pass'])
            || strtolower($incoming['scheme']) !== strtolower($site['scheme'])
            || strtolower($incoming['host']) !== strtolower($site['host'])
            || ($incoming['port'] ?? ($incoming['scheme'] === 'https' ? 443 : 80)) !== ($site['port'] ?? ($site['scheme'] === 'https' ? 443 : 80))
            || stripos($request->get_header('content-type'), 'application/json') !== 0
            || strlen($request->get_body()) > 4096) {
            return new WP_Error('bisclet_origin', __('Send a JSON request from this site.', 'bisclet'), array('status' => 403));
        }
        return true;
    }

    public static function uuid($value): bool {
        return is_string($value) && (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $value);
    }

    public static function validate($data) {
        if (!is_array($data) || !self::uuid($data['event_id'] ?? null) || !self::uuid($data['consent_id'] ?? null)
            || !in_array($data['action'] ?? null, array('accept', 'deny', 'change', 'revoke'), true)
            || !is_string($data['revision'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $data['revision'])
            || !is_array($data['categories'] ?? null) || count($data['categories']) !== 3
            || ($data['categories']['necessary'] ?? null) !== true
            || !is_bool($data['categories']['analytics'] ?? null) || !is_bool($data['categories']['marketing'] ?? null)
            || !is_string($data['locale'] ?? null) || !preg_match('/^[a-zA-Z_@-]{2,20}$/D', $data['locale'])) {
            return new WP_Error('bisclet_invalid', __('Invalid decision.', 'bisclet'), array('status' => 400));
        }
        if (array_key_exists('decided_at', $data)) {
            $value = $data['decided_at'];
            $format = 'Y-m-d\TH:i:s.v\Z';
            if (!is_string($value) || !preg_match('/^[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}\.[0-9]{3}Z$/D', $value)) {
                return new WP_Error('bisclet_invalid', __('Invalid decision time.', 'bisclet'), array('status' => 400));
            }
            $time = DateTimeImmutable::createFromFormat('!' . $format, $value, new DateTimeZone('UTC'));
            if (!$time || $time->format($format) !== $value) {
                return new WP_Error('bisclet_invalid', __('Invalid decision time.', 'bisclet'), array('status' => 400));
            }
        }
        if (in_array($data['action'], array('deny', 'revoke'), true) && ($data['categories']['analytics'] || $data['categories']['marketing'])) {
            return new WP_Error('bisclet_invalid', __('A refusal cannot enable optional categories.', 'bisclet'), array('status' => 400));
        }
        return true;
    }

    public static function record(WP_REST_Request $request) {
        global $wpdb;
        $data = $request->get_json_params();
        $valid = self::validate($data);
        if (is_wp_error($valid)) { return $valid; }
        $categories = array('necessary' => true, 'analytics' => $data['categories']['analytics'], 'marketing' => $data['categories']['marketing']);
        $canonical = array_intersect_key($data, array_flip(array('event_id', 'consent_id', 'action', 'revision', 'locale', 'decided_at')));
        ksort($canonical); $canonical['categories'] = $categories;
        $payload_hash = hash('sha256', wp_json_encode($canonical));
        $events = $wpdb->prefix . 'bisclet_events';
        $old = self::stored_event($data['event_id']);
        if ($old) {
            if (!hash_equals($old->payload_hash, $payload_hash)) {
                return new WP_Error('bisclet_duplicate', __('This identifier has already been used for a different decision.', 'bisclet'), array('status' => 409));
            }
            return self::receipt($data, (int) $old->expires_at);
        }
        // Short-lived, salted rate-limit key; the journal never records IP/UA/URLs.
        $address = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
        $bucket = 'bisclet_rate_' . substr(hash_hmac('sha256', $address . gmdate('Y-m-d-H'), wp_salt('nonce')), 0, 32);
        $count = (int) get_transient($bucket);
        if ($count >= 60) { return new WP_Error('bisclet_rate', __('Try again later.', 'bisclet'), array('status' => 429)); }
        set_transient($bucket, $count + 1, 10 * MINUTE_IN_SECONDS);
        $conditions = Bisclet::conditions();
        $revision = Bisclet::revision($conditions);
        if ($data['revision'] !== $revision || $data['locale'] !== $conditions['locale']) {
            return new WP_Error('bisclet_revision', __('The terms have changed. Reload the page.', 'bisclet'), array('status' => 409));
        }
        $used = array_column($conditions['services'], 'category');
        foreach (array('analytics', 'marketing') as $category) {
            if ($categories[$category] && !in_array($category, $used, true)) {
                return new WP_Error('bisclet_category', __('This category is not in use.', 'bisclet'), array('status' => 400));
            }
        }
        if ($categories['marketing'] && !Bisclet::documents_ready()) {
            return new WP_Error('bisclet_documents', __('The administrator has not configured the documents yet.', 'bisclet'), array('status' => 503));
        }
        $snapshots = $wpdb->prefix . 'bisclet_conditions';
        $snapshot = wp_json_encode($conditions, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomically insert one immutable terms snapshot per revision.
        $stored = $wpdb->query($wpdb->prepare('INSERT IGNORE INTO %i (revision, created_at, snapshot) VALUES (%s, %s, %s)', $snapshots, $revision, gmdate('Y-m-d H:i:s'), $snapshot));
        if ($stored === false) { return new WP_Error('bisclet_journal', __('The journal is unavailable.', 'bisclet'), array('status' => 503)); }
        $expiry = time() + $conditions['days'] * DAY_IN_SECONDS;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Consent is acknowledged only after insertion into the plugin's journal.
        $inserted = $wpdb->insert($events, array(
            'event_id' => $data['event_id'], 'consent_id' => $data['consent_id'],
            'server_timestamp' => gmdate('Y-m-d H:i:s'), 'action' => $data['action'],
            'decision_timestamp' => isset($data['decided_at']) ? str_replace('T', ' ', substr($data['decided_at'], 0, -1)) : null,
            'categories' => wp_json_encode($categories), 'revision' => $revision,
            'services_revision' => hash('sha256', wp_json_encode($conditions['services'])),
            'notice_revision' => $conditions['notice_revision'], 'policy_revision' => $conditions['policy_revision'],
            'locale' => $data['locale'], 'payload_hash' => $payload_hash, 'expires_at' => $expiry,
        ));
        if ($inserted === false) {
            // A concurrent retry may have won the unique event_id insertion.
            $old = self::stored_event($data['event_id']);
            if ($old) {
                if (hash_equals($old->payload_hash, $payload_hash)) { return self::receipt($data, (int) $old->expires_at); }
                return new WP_Error('bisclet_duplicate', __('This identifier has already been used for a different decision.', 'bisclet'), array('status' => 409));
            }
            return new WP_Error('bisclet_journal', __('The decision could not be saved.', 'bisclet'), array('status' => 503));
        }
        wp_cache_set_last_changed('bisclet_journal');
        return self::receipt($data, $expiry);
    }

    private static function stored_event(string $event_id): ?object {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A receipt must reflect the committed row, including a concurrent retry.
        return $wpdb->get_row($wpdb->prepare('SELECT payload_hash, expires_at FROM %i WHERE event_id = %s', $wpdb->prefix . 'bisclet_events', $event_id));
    }

    private static function receipt(array $data, int $expiry): WP_REST_Response {
        $receipt = array('event_id' => $data['event_id'], 'revision' => $data['revision'], 'expires_at' => $expiry, 'recorded' => true);
        if ($expiry > time()
            && $data['revision'] === Bisclet::revision(Bisclet::conditions())) {
            $receipt['choice_token'] = Bisclet_Entry::token($data, $expiry);
        }
        $response = new WP_REST_Response($receipt, 200);
        $response->header('Cache-Control', 'no-store, private');
        return $response;
    }

    public static function page(string $consent_id, int $page): array {
        global $wpdb;
        $key = md5(implode(':', array($wpdb->prefix, wp_cache_get_last_changed('bisclet_journal'), $consent_id, $page)));
        $rows = wp_cache_get($key, 'bisclet_journal');
        if (false !== $rows) { return $rows; }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Join this page of consent decisions to its immutable terms in the plugin tables.
        $rows = $wpdb->get_results($wpdb->prepare("SELECT e.*, c.snapshot FROM %i e LEFT JOIN %i c ON e.revision = c.revision
            WHERE (%s = '' OR e.consent_id = %s) ORDER BY COALESCE(e.decision_timestamp, e.server_timestamp) DESC, e.id DESC LIMIT 50 OFFSET %d",
            $wpdb->prefix . 'bisclet_events', $wpdb->prefix . 'bisclet_conditions', $consent_id, $consent_id, (max(1, $page) - 1) * 50));
        $snapshot_bytes = array_sum(array_map(static fn($row) => strlen($row->snapshot ?? ''), $rows));
        if ('' === $wpdb->last_error && $snapshot_bytes < 256 * KB_IN_BYTES) {
            wp_cache_set($key, $rows, 'bisclet_journal', MINUTE_IN_SECONDS);
        }
        return $rows;
    }

    public static function export_batch(string $consent_id, int $last_id): array {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Stream a batch from the journal by primary key without retaining copies of the export.
        return $wpdb->get_results($wpdb->prepare("SELECT e.*, c.snapshot FROM %i e LEFT JOIN %i c ON c.revision = e.revision WHERE e.id > %d AND (%s = '' OR e.consent_id = %s) ORDER BY e.id LIMIT 200",
            $wpdb->prefix . 'bisclet_events', $wpdb->prefix . 'bisclet_conditions', $last_id, $consent_id, $consent_id));
    }

    public static function cleanup(): void {
        global $wpdb;
        $days = max(1, (int) Bisclet::settings()['retention']);
        $cutoff = gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS);
        $events = $wpdb->prefix . 'bisclet_events'; $snapshots = $wpdb->prefix . 'bisclet_conditions';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Delete expired decisions in a bounded batch from the custom journal.
        $deleted = $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE server_timestamp < %s ORDER BY id LIMIT 500', $events, $cutoff));
        if ($deleted > 0) { wp_cache_set_last_changed('bisclet_journal'); }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Remove only snapshots with no remaining decision in the database.
        $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE created_at < %s AND revision NOT IN (SELECT revision FROM %i) LIMIT 100', $snapshots, $cutoff, $events));
    }
}
