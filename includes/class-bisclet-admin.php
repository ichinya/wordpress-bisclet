<?php
defined('ABSPATH') || exit;

final class Bisclet_Admin {
    public static function boot(): void {
        add_action('admin_menu', static function () {
            add_options_page(__('Bisclet', 'bisclet'), __('Bisclet', 'bisclet'), 'manage_options', 'bisclet', array(__CLASS__, 'page'));
        });
        add_action('admin_init', static function () {
            register_setting('bisclet', 'bisclet_settings', array('type' => 'array', 'sanitize_callback' => array(__CLASS__, 'sanitize')));
            $settings = Bisclet::settings();
            /* translators: 1: browser choice lifetime in days, 2: journal retention in days. */
            $privacy = sprintf(__('We store your cookie choice in your browser for %1$d days. The site keeps a random identifier, your category choices, the time, and the version of the terms in its journal for %2$d days. You can change your choice using the “Cookie settings” button.', 'bisclet'), $settings['days'], $settings['retention']);
            if (!empty($settings['counter'])) {
                $privacy .= ' ' . (Bisclet::metrica_notice(Bisclet::services())
                    ? __('Your browser connects to Yandex Metrica when a page opens unless you have disabled analytics. The service may receive the page URL, referrer, IP address, browser details, and cookie identifiers to measure site traffic.', 'bisclet')
                    : __('If you allow analytics, your browser connects to Yandex Metrica. The service may receive the page URL, referrer, IP address, browser details, and cookie identifiers to measure site traffic.', 'bisclet'));
            }
            if (!empty($settings['other_analytics'])) {
                $privacy .= ' ' . __('If you allow analytics, the site may load traffic statistics counters configured by the site owner.', 'bisclet');
            }
            wp_add_privacy_policy_content('Bisclet', wpautop(esc_html($privacy)));
        });
        add_action('admin_post_bisclet_export', array(__CLASS__, 'export'));
        add_filter('plugin_action_links_' . plugin_basename(BISCLET_FILE), static function ($links) {
            array_unshift($links, '<a href="' . esc_url(admin_url('options-general.php?page=bisclet')) . '">' . esc_html__('Settings', 'bisclet') . '</a>');
            return $links;
        });
    }

    public static function sanitize($input): array {
        $old = Bisclet::settings(); $out = $old;
        if (!is_array($input)) { return $out; }
        foreach (array('title', 'notice_revision', 'policy_revision') as $field) {
            if (isset($input[$field]) && is_scalar($input[$field])) { $out[$field] = mb_substr(sanitize_text_field((string) $input[$field]), 0, $field === 'title' ? 200 : 100); }
        }
        foreach (array('text', 'policy_text', 'consent_text') as $field) {
            if (isset($input[$field]) && is_scalar($input[$field])) { $out[$field] = sanitize_textarea_field((string) $input[$field]); }
        }
        foreach (array('policy_url', 'consent_url') as $field) {
            if (isset($input[$field]) && is_scalar($input[$field])) { $out[$field] = esc_url_raw((string) $input[$field], array('http', 'https')); }
        }
        foreach (array('days' => 730, 'retention' => 3650) as $field => $max) {
            if (isset($input[$field])) { $out[$field] = max(1, min($max, absint($input[$field]))); }
        }
        if (isset($input['color']) && is_string($input['color'])) { $out['color'] = sanitize_hex_color($input['color']) ?: $old['color']; }
        if (isset($input['position'])) { $out['position'] = $input['position'] === 'top' ? 'top' : 'bottom'; }
        if (isset($input['counter']) || isset($input['other_analytics'])) {
            $out['other_analytics'] = !empty($input['other_analytics']);
        }
        if (isset($input['counter'])) {
            $counter = is_scalar($input['counter']) ? trim((string) $input['counter']) : '';
            if ($counter === '' || preg_match('/^[1-9][0-9]{0,14}$/D', $counter)) { $out['counter'] = $counter; }
            else { add_settings_error('bisclet', 'counter', __('The counter ID must contain 1 to 15 digits and start with a nonzero digit.', 'bisclet')); }
            if (!defined('BISCLET_METRICA_NOTICE')) {
                $out['metrica_notice'] = ($input['metrica_notice'] ?? '') === '1' && $counter !== '' && $counter === $out['counter'];
            }
            $out['clickmap'] = !empty($input['clickmap']); $out['track_links'] = !empty($input['track_links']);
        }
        if (!$out['title']) { $out['title'] = Bisclet::defaults()['title']; }
        foreach (array('notice_revision', 'policy_revision') as $field) { if (!$out[$field]) { $out[$field] = '1'; } }
        // Unedited defaults follow the visitor's language, including after saving another tab.
        $stored = (array) get_option('bisclet_settings', array());
        $defaults = Bisclet::defaults();
        foreach (array('title', 'text') as $field) {
            if (!array_key_exists($field, $stored) && $out[$field] === $defaults[$field]) { unset($out[$field]); }
        }
        return $out;
    }

    private static function input(string $key, string $label, string $type = 'text'): void {
        $s = Bisclet::settings();
        echo '<tr><th scope="row"><label for="bisclet-' . esc_attr($key) . '">' . esc_html($label) . '</label></th><td>';
        if ($type === 'textarea') {
            echo '<textarea class="large-text" rows="6" id="bisclet-' . esc_attr($key) . '" name="bisclet_settings[' . esc_attr($key) . ']">' . esc_textarea($s[$key]) . '</textarea>';
        } else {
            echo '<input class="regular-text" id="bisclet-' . esc_attr($key) . '" name="bisclet_settings[' . esc_attr($key) . ']" type="' . esc_attr($type) . '" value="' . esc_attr($s[$key]) . '"' . ($type === 'number' ? ' min="1"' : '') . '>';
        }
        echo '</td></tr>';
    }

    public static function page(): void {
        if (!current_user_can('manage_options')) { return; }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation for an administrator. Settings writes go through options.php.
        $tab = isset($_GET['tab']) && is_string($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'banner';
        if (!in_array($tab, array('banner', 'services', 'journal'), true)) { $tab = 'banner'; }
        echo '<div class="wrap"><h1>' . esc_html__('Bisclet', 'bisclet') . ' <small>' . esc_html(BISCLET_VERSION) . '</small></h1><p>' . esc_html__('Manage cookie consent and optional services on this site.', 'bisclet') . '</p>';
        settings_errors();
        if (function_exists('liliadna_fox_consent_enabled') && liliadna_fox_consent_enabled() && !apply_filters('bisclet_server_choice_required', false)) {
            echo '<div class="notice notice-warning inline"><p>' . esc_html__('The liliadna-fox theme has its own mandatory consent screen. It skips the hooks that display the banner and restricts REST access for visitors who have not accepted the old terms. Coordinate the replacement of the old cookie mechanism before enabling Bisclet. Configure age verification separately.', 'bisclet') . '</p></div>';
        }
        $htaccess = ABSPATH . '.htaccess';
        if (is_readable($htaccess) && strpos((string) file_get_contents($htaccess, false, null, 0, 131072), 'liliadna_access_test') !== false) {
            echo '<div class="notice notice-warning inline"><p>' . esc_html__('The .htaccess file redirects visitors with the liliadna_access_test cookie to consent-test.html. This happens before WordPress loads and can hide the banner and the plugin’s REST endpoint.', 'bisclet') . '</p></div>';
        }
        if (Bisclet::metrica_notice(Bisclet::services())) {
            echo '<div class="notice notice-info inline"><p>' . esc_html__('Metrica starts on page load unless the visitor has disabled analytics. “Got it” only dismisses the notice. Visitors can change their choice in Cookie settings.', 'bisclet') . '</p></div>';
        } elseif (!Bisclet::documents_ready()) { echo '<div class="notice notice-info inline"><p>' . esc_html__('Statistics can be allowed from the banner right away. Enter separate URLs and full texts for the privacy policy and consent statement to show them in the banner or enable marketing.', 'bisclet') . '</p></div>'; }
        echo '<nav class="nav-tab-wrapper">';
        foreach (array('banner' => __('Banner and documents', 'bisclet'), 'services' => __('Services', 'bisclet'), 'journal' => __('Journal', 'bisclet')) as $key => $label) {
            echo '<a class="nav-tab' . ($tab === $key ? ' nav-tab-active' : '') . '" href="' . esc_url(admin_url('options-general.php?page=bisclet&tab=' . $key)) . '">' . esc_html($label) . '</a>';
        }
        echo '</nav>';
        if ($tab === 'journal') { self::journal(); echo '</div>'; return; }
        echo '<form method="post" action="options.php">'; settings_fields('bisclet');
        echo '<table class="form-table" role="presentation">';
        if ($tab === 'banner') {
            self::input('title', __('Heading', 'bisclet')); self::input('text', __('Banner text', 'bisclet'), 'textarea');
            self::input('color', __('Button color', 'bisclet'), 'color');
            echo '<tr><th>' . esc_html__('Position', 'bisclet') . '</th><td><select name="bisclet_settings[position]"><option value="bottom"' . selected(Bisclet::settings()['position'], 'bottom', false) . '>' . esc_html__('Bottom', 'bisclet') . '</option><option value="top"' . selected(Bisclet::settings()['position'], 'top', false) . '>' . esc_html__('Top', 'bisclet') . '</option></select></td></tr>';
            self::input('days', __('Remember choices for (days)', 'bisclet'), 'number');
            self::input('policy_url', __('Privacy policy URL', 'bisclet'), 'url'); self::input('consent_url', __('Consent statement URL', 'bisclet'), 'url');
            self::input('policy_text', __('Full privacy policy', 'bisclet'), 'textarea'); self::input('consent_text', __('Full consent statement', 'bisclet'), 'textarea');
            self::input('notice_revision', __('Banner and consent version', 'bisclet')); self::input('policy_revision', __('Privacy policy version', 'bisclet'));
        } else {
            self::input('counter', __('Metrica counter ID', 'bisclet'));
            echo '<tr><th>' . esc_html__('Cookie notice', 'bisclet') . '</th><td><label><input type="checkbox" name="bisclet_settings[metrica_notice]" value="1"'
                . checked(Bisclet::notice_enabled(), true, false) . disabled(defined('BISCLET_METRICA_NOTICE'), true, false) . '> '
                . esc_html__('Start Metrica on page load and show a short notice instead of asking first', 'bisclet') . '</label>';
            echo '<p class="description">' . esc_html__('Off by default. Only applies when Metrica is the only service and no shared entry form is required. Previous refusals are respected.', 'bisclet') . '</p></td></tr>';
            foreach (array('clickmap' => __('Click maps', 'bisclet'), 'track_links' => __('Link tracking', 'bisclet')) as $key => $label) {
                echo '<tr><th>' . esc_html($label) . '</th><td><label><input type="checkbox" name="bisclet_settings[' . esc_attr($key) . ']" value="1"' . checked(Bisclet::settings()[$key], true, false) . '> ' . esc_html__('Enable when Metrica runs', 'bisclet') . '</label></td></tr>';
            }
            echo '<tr><th>' . esc_html__('Other analytics', 'bisclet') . '</th><td><label><input type="checkbox" name="bisclet_settings[other_analytics]" value="1"' . checked(Bisclet::settings()['other_analytics'], true, false) . '> ' . esc_html__('Show the analytics choice in the banner for counters outside this adapter', 'bisclet') . '</label></td></tr>';
        }
        echo '</table>';
        if ($tab === 'banner') { echo '<p>' . esc_html__('Increase the relevant version when the purposes or documents change materially. Correcting a typo or changing a color preserves existing choices. The document text in the snapshot should match the linked pages.', 'bisclet') . '</p>'; }
        else { echo '<p>' . esc_html__('This adapter does not enable Session Replay, ecommerce, advertising extensions, or Yandex Tag Manager. Check the counter settings in your Yandex account as well. Connect other counters to Bisclet using its JavaScript events or the WP Consent API.', 'bisclet') . '</p>'; }
        submit_button(); echo '</form>';
        if ($tab === 'banner') {
            $preview_url = add_query_arg('bisclet_preview', wp_create_nonce('bisclet_preview'), home_url('/'));
            echo '<h2>' . esc_html__('Preview', 'bisclet') . '</h2><p>' . esc_html__('Preview the saved banner on your site. The preview does not record choices or load managed services.', 'bisclet') . '</p><a class="button" href="' . esc_url($preview_url) . '" target="_blank" rel="noopener">' . esc_html__('Preview banner', 'bisclet') . '</a>';
            echo '<p>' . sprintf(
                /* translators: %s: settings shortcode displayed as code. */
                esc_html__('A link to change cookie settings appears in the footer. To place it elsewhere, use the shortcode %s.', 'bisclet'),
                '<code>[bisclet_settings]</code>'
            ) . '</p>';
        } else { self::services(); }
        echo '</div>';
    }

    private static function services(): void {
        echo '<h2>' . esc_html__('Managed services', 'bisclet') . '</h2><table class="widefat striped"><thead><tr><th>' . esc_html__('Service', 'bisclet') . '</th><th>' . esc_html__('Category and purpose', 'bisclet') . '</th><th>' . esc_html__('Domains', 'bisclet') . '</th><th>' . esc_html__('How it stops', 'bisclet') . '</th></tr></thead><tbody>';
        foreach (Bisclet::services() as $service) {
            echo '<tr><td>' . esc_html($service['name']) . '<br><code>' . esc_html($service['id']) . '</code></td><td>' . esc_html($service['category'] . ': ' . $service['purpose']) . '</td><td>' . esc_html(implode(', ', $service['domains'])) . '</td><td>' . esc_html($service['stop']) . '</td></tr>';
        }
        if (!Bisclet::services()) { echo '<tr><td colspan="4">' . esc_html__('No optional services are configured.', 'bisclet') . '</td></tr>'; }
        echo '</tbody></table><h2>' . esc_html__('Diagnostics', 'bisclet') . '</h2><p>' . esc_html__('Bisclet checks the active theme, widgets, and plugins for known Metrica, Google, and VK signatures. Inspect any sources listed here. The check covers only these signatures and cannot inspect the contents of a tag manager container.', 'bisclet') . '</p>';
        $conflicts = self::conflicts();
        if (!$conflicts) { echo '<p>' . sprintf(
                /* translators: %s: browser console command displayed as code. */
                esc_html__('No known signatures were found in the sources checked. To check your browser, open the site and run %s.', 'bisclet'),
                '<code>Bisclet.diagnostics()</code>'
            ) . '</p>'; }
        else { echo '<ul>'; foreach ($conflicts as $source) { echo '<li><code>' . esc_html($source) . '</code></li>'; } echo '</ul><p>' . esc_html__('Remove duplicate integrations from the listed sources. Bisclet manages only services in its registry.', 'bisclet') . '</p>'; }
    }

    public static function conflicts(): array {
        $found = array(); $budget = 300;
        $roots = array_unique(array(get_stylesheet_directory(), get_template_directory()));
        foreach ((array) get_option('active_plugins', array()) as $file) {
            if ($file !== plugin_basename(BISCLET_FILE)) { $roots[] = is_dir(WP_PLUGIN_DIR . '/' . dirname($file)) && dirname($file) !== '.' ? WP_PLUGIN_DIR . '/' . dirname($file) : WP_PLUGIN_DIR . '/' . $file; }
        }
        foreach ($roots as $root) {
            if (!file_exists($root) || $budget <= 0) { continue; }
            try {
                $files = is_file($root) ? array(new SplFileInfo($root)) : new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
                foreach ($files as $file) {
                    if ($budget-- <= 0) { break; }
                    if (!$file->isFile() || $file->isLink() || !in_array(strtolower($file->getExtension()), array('php', 'js', 'html'), true) || $file->getSize() > 524288) { continue; }
                    if (preg_match('~mc\.yandex\.(ru|com)/(metrika|watch)|googletagmanager\.com|google-analytics\.com|top\.mail\.ru/js|VK\.Retargeting~i', (string) file_get_contents($file->getPathname()))) {
                        $found[] = str_replace(ABSPATH, '', $file->getPathname());
                    }
                }
            } catch (UnexpectedValueException $error) {
                /* translators: %s: name of the directory being checked. */
                $found[] = sprintf(__('Unable to inspect source: %s', 'bisclet'), basename($root));
            }
        }
        $widgets = wp_json_encode(array(get_option('widget_text'), get_option('widget_custom_html')));
        if (preg_match('~mc\.yandex|googletagmanager|google-analytics|VK\.Retargeting~i', $widgets)) { $found[] = __('Widgets: text or HTML', 'bisclet'); }
        return array_slice(array_unique($found), 0, 30);
    }

    private static function consent_filter(): ?string {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Bookmarkable read-only journal filter. The CSV action separately verifies its nonce.
        $search = isset($_GET['consent_id']) && is_string($_GET['consent_id']) ? strtolower(sanitize_text_field(wp_unslash($_GET['consent_id']))) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only an absent or explicitly empty filter selects the full journal.
        if (isset($_GET['consent_id']) && '' !== $_GET['consent_id'] && !Bisclet_Journal::uuid($search)) {
            return null;
        }
        return $search;
    }

    private static function journal(): void {
        $search = self::consent_filter();
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only pagination on the capability-checked journal page.
        $page = isset($_GET['paged']) && is_string($_GET['paged']) ? sanitize_text_field(wp_unslash($_GET['paged'])) : '';
        $page = filter_var($page, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1, 'max_range' => intdiv(PHP_INT_MAX, 50)))) ?: 1;
        echo '<form method="get"><input type="hidden" name="page" value="bisclet"><input type="hidden" name="tab" value="journal"><p><label>' . esc_html__('Consent ID', 'bisclet') . ' <input class="regular-text" name="consent_id" value="' . esc_attr($search ?? '') . '"></label> <button class="button">' . esc_html__('Search', 'bisclet') . '</button></p></form>';
        if (null === $search) {
            echo '<div class="notice notice-error inline"><p>' . esc_html__('Enter a consent ID from the journal.', 'bisclet') . '</p></div>';
            return;
        }
        $rows = Bisclet_Journal::page($search, $page);
        echo '<form method="post" action="options.php">'; settings_fields('bisclet');
        echo '<table class="form-table">'; self::input('retention', __('Keep journal entries for (days)', 'bisclet'), 'number'); echo '</table>'; submit_button(__('Save retention period', 'bisclet')); echo '</form>';
        echo '<p>' . esc_html__('The newest choices appear first, using the browser time (UTC). For older entries, the journal uses the time the server received them. The CSV lists entries in the order received and includes both timestamps.', 'bisclet') . '</p>';
        echo '<p>' . esc_html__('WP-Cron removes up to 500 expired choices per run. Each snapshot is kept until its last journal entry is removed.', 'bisclet') . '</p>';
        $export = wp_nonce_url(admin_url('admin-post.php?action=bisclet_export&consent_id=' . rawurlencode($search)), 'bisclet_export');
        echo '<p><a class="button" href="' . esc_url($export) . '">' . esc_html__('Export CSV with terms', 'bisclet') . '</a></p><table class="widefat striped"><thead><tr><th>' . esc_html__('Chosen / received (UTC)', 'bisclet') . '</th><th>' . esc_html__('Decision', 'bisclet') . '</th><th>' . esc_html__('Categories', 'bisclet') . '</th><th>' . esc_html__('Identifiers', 'bisclet') . '</th><th>' . esc_html__('Terms', 'bisclet') . '</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            $snapshot = $row->snapshot;
            echo '<tr><td>' . esc_html($row->decision_timestamp ?? '—') . '<br>' . esc_html($row->server_timestamp) . '</td><td>' . esc_html($row->action) . '</td><td><code>' . esc_html($row->categories) . '</code></td><td>' . esc_html__('Consent:', 'bisclet') . ' <code>' . esc_html($row->consent_id) . '</code><br>' . esc_html__('Event:', 'bisclet') . ' <code>' . esc_html($row->event_id) . '</code></td><td><details><summary>' . esc_html(substr($row->revision, 0, 12)) . '</summary><pre style="white-space:pre-wrap;max-width:600px;max-height:350px;overflow:auto">' . esc_html(wp_json_encode(json_decode($snapshot ?: '{}'), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '</pre></details></td></tr>';
        }
        if (!$rows) { echo '<tr><td colspan="5">' . esc_html__('No choices have been recorded yet.', 'bisclet') . '</td></tr>'; }
        echo '</tbody></table><p>';
        if ($page > 1) { echo '<a class="button" href="' . esc_url(add_query_arg('paged', $page - 1)) . '">' . esc_html__('← Previous', 'bisclet') . '</a> '; }
        if (count($rows) === 50) { echo '<a class="button" href="' . esc_url(add_query_arg('paged', $page + 1)) . '">' . esc_html__('Next →', 'bisclet') . '</a>'; }
        echo '</p>';
    }

    public static function csv_cell($value): string {
        $value = (string) $value;
        return preg_match('/^[\s]*[=+@-]/u', $value) ? "'" . $value : $value;
    }

    public static function export(): void {
        if (!current_user_can('manage_options')) { wp_die(esc_html__('Access denied.', 'bisclet'), '', array('response' => 403)); }
        check_admin_referer('bisclet_export');
        $search = self::consent_filter();
        if (null === $search) {
            wp_die(esc_html__('Enter a consent ID from the journal.', 'bisclet'), '', array('response' => 400));
        }
        nocache_headers(); header('Content-Type: text/csv; charset=UTF-8'); header('Content-Disposition: attachment; filename="bisclet-journal-' . gmdate('Y-m-d') . '.csv"');
        $output = fopen('php://output', 'w');
        echo "\xEF\xBB\xBF";
        fputcsv($output, array('event_id', 'consent_id', 'server_timestamp_utc', 'action', 'categories', 'revision', 'services_revision', 'notice_revision', 'policy_revision', 'locale', 'conditions_json', 'decision_timestamp_utc'), ',', '"', '');
        $last = 0;
        do {
            $rows = Bisclet_Journal::export_batch($search, $last);
            foreach ($rows as $row) {
                $last = (int) $row->id;
                fputcsv($output, array_map(array(__CLASS__, 'csv_cell'), array($row->event_id, $row->consent_id, $row->server_timestamp, $row->action, $row->categories, $row->revision, $row->services_revision, $row->notice_revision, $row->policy_revision, $row->locale, $row->snapshot, $row->decision_timestamp)), ',', '"', '');
            }
        } while (count($rows) === 200);
        exit;
    }
}
