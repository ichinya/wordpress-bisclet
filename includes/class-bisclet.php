<?php
defined('ABSPATH') || exit;

final class Bisclet {
    private static bool $preview = false;
    private static bool $settings_button_rendered = false;
    private static ?array $reader_choice = null;

    public static function boot(): void {
        if (get_option('bisclet_schema') !== BISCLET_VERSION) {
            Bisclet_Journal::install();
        }
        if (!wp_next_scheduled('bisclet_cleanup')) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'bisclet_cleanup');
        }
        add_action('rest_api_init', array('Bisclet_Journal', 'routes'));
        add_action('bisclet_cleanup', array('Bisclet_Journal', 'cleanup'));
        add_action('template_redirect', array(__CLASS__, 'prepare_preview'), 0);
        add_action('template_redirect', array(__CLASS__, 'prepare_reader_choice'), 1);
        add_action('wp_enqueue_scripts', array(__CLASS__, 'assets'), 1);
        add_action('wp_footer', array(__CLASS__, 'markup'), 5);
        add_action('wp_footer', array(__CLASS__, 'footer_button'), 99);
        add_shortcode('bisclet_settings', array(__CLASS__, 'shortcode'));
        if (is_admin()) { Bisclet_Admin::boot(); }
    }

    public static function defaults(): array {
        return array(
            'title' => __('Cookie settings', 'bisclet'),
            'text' => __('We use essential cookies to run this site. Optional services load only with your permission. You can change your choice at any time.', 'bisclet'),
            'notice_revision' => '1', 'policy_revision' => '1',
            'policy_url' => '', 'consent_url' => '', 'policy_text' => '', 'consent_text' => '',
            'days' => 180, 'retention' => 365, 'color' => '#25634a', 'position' => 'bottom',
            'counter' => '', 'metrica_notice' => false, 'track_links' => false, 'clickmap' => false, 'other_analytics' => false,
        );
    }

    public static function settings(): array {
        return array_merge(self::defaults(), (array) get_option('bisclet_settings', array()));
    }

    public static function notice_enabled(): bool {
        return defined('BISCLET_METRICA_NOTICE') ? BISCLET_METRICA_NOTICE === true : self::settings()['metrica_notice'] === true;
    }

    public static function metrica_notice(array $services): bool {
        if (!self::notice_enabled() || count($services) !== 1 || apply_filters('bisclet_server_choice_required', false)) { return false; }
        // A local preview can replace the built-in adapter with an inert placeholder.
        $service = $services['metrica'] ?? $services['metrica_local_preview'] ?? null;
        return ($service['category'] ?? '') === 'analytics';
    }

    public static function services(): array {
        $s = self::settings();
        $services = array();
        if (preg_match('/^[1-9][0-9]{0,14}$/D', (string) $s['counter'])) {
            $purpose = match (true) {
                $s['clickmap'] && $s['track_links'] => __('Site traffic statistics, click maps, and link tracking', 'bisclet'),
                (bool) $s['clickmap'] => __('Site traffic statistics and click maps', 'bisclet'),
                (bool) $s['track_links'] => __('Site traffic statistics and link tracking', 'bisclet'),
                default => __('Site traffic statistics', 'bisclet'),
            };
            $services['metrica'] = array(
                'id' => 'metrica', 'name' => __('Yandex Metrica', 'bisclet'), 'category' => 'analytics',
                'purpose' => $purpose,
                'domains' => array('mc.yandex.ru', 'mc.yandex.com'),
                'cookies' => array('_ym_*', 'yabs-sid'), 'storage' => array('_ym*'),
                'revision' => '1', 'stop' => 'destruct + reload',
                'config' => array('counter' => (string) $s['counter'], 'clickmap' => (bool) $s['clickmap'], 'trackLinks' => (bool) $s['track_links']),
            );
        }
        if (!empty($s['other_analytics'])) {
            $services['analytics'] = array(
                'id' => 'analytics', 'name' => __('Other analytics', 'bisclet'), 'category' => 'analytics',
                'purpose' => __('Site traffic statistics', 'bisclet'),
                'revision' => '1', 'stop' => 'reload',
            );
        }
        // Only trusted PHP integrations register services; no arbitrary JavaScript setting.
        $registered = apply_filters('bisclet_services', $services);
        $result = array();
        foreach ((array) $registered as $id => $service) {
            if (!is_array($service) || !preg_match('/^[a-z][a-z0-9_-]{0,49}$/D', (string) $id)
                || !in_array($service['category'] ?? '', array('analytics', 'marketing'), true)
                || empty($service['name']) || empty($service['purpose']) || empty($service['revision'])) { continue; }
            $result[$id] = array_merge(array('domains' => array(), 'cookies' => array(), 'storage' => array(), 'config' => array(), 'stop' => 'reload'), $service, array('id' => $id));
        }
        ksort($result);
        return $result;
    }

    public static function conditions(): array {
        $s = self::settings();
        $services = self::services();
        return array(
            'title' => $s['title'], 'text' => self::metrica_notice($services) ? __('We use cookies.', 'bisclet') : $s['text'],
            'notice_revision' => $s['notice_revision'], 'policy_revision' => $s['policy_revision'],
            'policy_url' => $s['policy_url'], 'consent_url' => $s['consent_url'],
            'policy_text' => $s['policy_text'], 'consent_text' => $s['consent_text'],
            'days' => (int) $s['days'], 'locale' => get_locale(), 'services' => $services,
        );
    }

    public static function revision(array $conditions): string {
        return hash('sha256', wp_json_encode($conditions, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public static function consent_revision(array $conditions): string {
        // Bump explicit document versions for material edits. Cosmetic text edits
        // get a new evidence snapshot without revoking an existing decision.
        return self::revision(array_intersect_key($conditions, array_flip(array('notice_revision', 'policy_revision', 'services', 'days', 'locale'))));
    }

    public static function documents_ready(): bool {
        $s = self::settings();
        return $s['policy_url'] && $s['consent_url'] && $s['policy_url'] !== $s['consent_url'] && trim($s['policy_text']) !== '' && trim($s['consent_text']) !== '';
    }

    public static function category_meta(): array {
        return array(
            'analytics' => array(
                'label' => __('Analytics', 'bisclet'),
                'description' => __('Site traffic statistics', 'bisclet'),
            ),
            'marketing' => array(
                'label' => __('Marketing', 'bisclet'),
                'description' => __('Advertising measurement', 'bisclet'),
            ),
        );
    }

    public static function category_ready(string $category): bool {
        return $category === 'analytics' || ($category === 'marketing' && self::documents_ready());
    }

    public static function messages(): array {
        return array(
            'unconfirmed' => __('Your latest choice has not been confirmed. Check the categories and save again.', 'bisclet'),
            'changed' => __('The terms have changed. Reload the page.', 'bisclet'),
            'recordFailed' => __('Your choice could not be recorded.', 'bisclet'),
            'noReceipt' => __('The server did not confirm your choice.', 'bisclet'),
            'preview' => __('Preview mode: choices are not saved and services are not started.', 'bisclet'),
            'documentsMissing' => __('Only essential cookies can be saved right now.', 'bisclet'),
            'saving' => __('Saving your choice…', 'bisclet'),
            'savingRefusal' => __('Only essential cookies are allowed. Saving your choice…', 'bisclet'),
            'saved' => __('Your choice has been saved.', 'bisclet'),
            'essentialOnly' => __('Only essential cookies are allowed.', 'bisclet'),
            /* translators: %s: comma-separated names of the allowed cookie categories. */
            'allowedCategories' => __('Allowed cookie categories — %s.', 'bisclet'),
            'pageOnly' => __('Your choice applies to this page. Your browser blocked storage.', 'bisclet'),
            /* translators: %s: reason the server could not record the choice. */
            'grantFailed' => __('Your new permission has not taken effect. %s Try again when the connection is restored.', 'bisclet'),
            /* translators: %s: reason the server could not record the choice. */
            'refusalActive' => __('Your refusal is in effect. %s Recording will be retried up to twice.', 'bisclet'),
            'externalCounter' => __('Bisclet detected a Metrica counter loaded outside the plugin.', 'bisclet'),
            'timeout' => __('Metrica did not respond.', 'bisclet'),
            'loadFailed' => __('Metrica could not be loaded.', 'bisclet'),
        );
    }

    public static function config(): array {
        $conditions = self::conditions();
        return array(
            'endpoint' => rest_url('bisclet/v1/decision'), 'revision' => self::revision($conditions),
            'consentRevision' => self::consent_revision($conditions),
            'metricaNotice' => self::metrica_notice($conditions['services']),
            'days' => $conditions['days'], 'locale' => $conditions['locale'],
            'services' => array_values($conditions['services']), 'documentsReady' => (bool) self::documents_ready(),
            'storageKey' => 'bisclet:' . substr(hash('sha256', home_url('/')), 0, 12),
            'preview' => self::$preview, 'messages' => self::messages(),
        );
    }

    public static function prepare_preview(): void {
        if (!isset($_GET['bisclet_preview'])) { return; }
        nocache_headers();
        $nonce = is_string($_GET['bisclet_preview']) ? sanitize_text_field(wp_unslash($_GET['bisclet_preview'])) : '';
        if (!current_user_can('manage_options') || !wp_verify_nonce($nonce, 'bisclet_preview')) {
            wp_die(esc_html__('Open a new preview link from the plugin settings.', 'bisclet'), '', array('response' => 403));
        }
        self::$preview = true;
    }

    public static function prepare_reader_choice(): void {
        if (!isset($_COOKIE[Bisclet_Entry::cookie_name()])) { return; }
        self::$reader_choice = Bisclet_Entry::browser_seed();
        if (self::$reader_choice !== null) {
            if (!defined('DONOTCACHEPAGE')) { define('DONOTCACHEPAGE', true); }
            nocache_headers();
            header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
            header('Vary: Cookie', false);
        }
    }

    public static function assets(): void {
        if (is_feed() || is_trackback()) { return; }
        wp_enqueue_style('bisclet', plugins_url('assets/consent.css', BISCLET_FILE), array(), BISCLET_VERSION);
        wp_enqueue_script('bisclet', plugins_url('assets/consent.js', BISCLET_FILE), array(), BISCLET_VERSION, array('in_footer' => true, 'strategy' => 'defer'));
        $config = self::config();
        $config['choiceCookie'] = Bisclet_Entry::cookie_name();
        $config['readerRequired'] = (bool) apply_filters('bisclet_server_choice_required', false);
        $config['readerChoice'] = self::$reader_choice;
        wp_add_inline_script('bisclet', 'window.BiscletConfig=' . wp_json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';', 'before');
        do_action('bisclet_enqueue_adapters');
    }

    public static function shortcode(): string {
        return self::settings_button();
    }

    /** The reader integration can supply a GET form that also works without JavaScript. */
    public static function settings_button(bool $block = false): string {
        $form = apply_filters('bisclet_settings_form', null);
        if ($form && self::$settings_button_rendered) { return ''; }
        self::$settings_button_rendered = true;
        $wrapper = $block ? get_block_wrapper_attributes(array('class' => 'wp-block-button')) : 'class="wp-block-button"';
        $button = 'class="wp-block-button__link wp-element-button bisclet-open" data-bisclet-open';
        if ($form) {
            return '<form ' . $wrapper . ' method="get" action="' . esc_url($form['action']) . '"><button type="submit" '
                . $button . ' name="' . esc_attr($form['name']) . '" value="' . esc_attr($form['value']) . '">'
                . esc_html($form['label']) . '</button></form>';
        }
        return '<div ' . $wrapper . '><button type="button" ' . $button . '>' . esc_html__('Cookie settings', 'bisclet') . '</button></div>';
    }

    public static function footer_button(): void {
        if (is_feed() || is_trackback() || self::$settings_button_rendered) { return; }
        echo '<div class="bisclet-footer">' . self::settings_button() . '</div>';
    }

    public static function markup(): void {
        if (is_feed() || is_trackback()) { return; }
        $s = self::settings(); $services = self::services();
        if (self::metrica_notice($services)) :
            $s['text'] = __('We use cookies.', 'bisclet');
            ?>
            <aside id="bisclet-notice" class="bisclet bisclet-notice bisclet-<?php echo esc_attr($s['position']); ?>" style="--bisclet-accent:<?php echo esc_attr($s['color']); ?>" aria-label="<?php esc_attr_e('Cookie notice', 'bisclet'); ?>" hidden>
                <p><?php echo esc_html($s['text']); ?></p>
                <button type="button" class="bisclet-primary" data-bisclet-dismiss><?php esc_html_e('Got it', 'bisclet'); ?></button>
            </aside>
        <?php endif; ?>
        <div id="bisclet" class="bisclet bisclet-<?php echo esc_attr($s['position']); ?>" style="--bisclet-accent:<?php echo esc_attr($s['color']); ?>" hidden>
            <section class="bisclet-panel" role="region" aria-labelledby="bisclet-title">
                <div class="bisclet-heading"><span class="bisclet-mark" aria-hidden="true">◌</span><h2 id="bisclet-title"><?php echo esc_html($s['title']); ?></h2><button type="button" data-bisclet-close aria-label="<?php esc_attr_e('Close settings', 'bisclet'); ?>">×</button></div>
                <p><?php echo esc_html($s['text']); ?></p>
                <div id="bisclet-details" hidden>
                    <div class="bisclet-category"><label><input type="checkbox" checked disabled> <strong><?php esc_html_e('Essential', 'bisclet'); ?></strong></label><p><?php esc_html_e('These cookies keep the site running, let you sign in, and remember your choice. They are always on.', 'bisclet'); ?></p></div>
                    <?php foreach (self::category_meta() as $category => $meta) :
                        $members = array_filter($services, static fn($item) => $item['category'] === $category);
                        if (!$members) { continue; } ?>
                        <div class="bisclet-category"><label><input type="checkbox" data-bisclet-category="<?php echo esc_attr($category); ?>"> <strong><?php echo esc_html($meta['label']); ?></strong></label>
                            <p><?php echo esc_html($meta['description']); ?></p>
                        </div>
                    <?php endforeach; ?>
                    <div class="bisclet-detail-actions">
                        <button type="button" class="bisclet-primary" data-bisclet-save><?php esc_html_e('Save choices', 'bisclet'); ?></button>
                        <button type="button" data-bisclet-revoke><?php esc_html_e('Withdraw consent', 'bisclet'); ?></button>
                        <?php if (!self::$preview) { do_action('bisclet_settings_actions'); } ?>
                    </div>
                </div>
                <div class="bisclet-actions"><button type="button" data-bisclet-deny><?php esc_html_e('Essential only', 'bisclet'); ?></button><button type="button" data-bisclet-customize aria-controls="bisclet-details" aria-expanded="false"><?php esc_html_e('Customize', 'bisclet'); ?></button><button type="button" class="bisclet-primary" data-bisclet-allow><?php esc_html_e('Allow all', 'bisclet'); ?></button></div>
                <div class="bisclet-documents">
                    <?php if ($s['policy_url']) : ?><a href="<?php echo esc_url($s['policy_url']); ?>" target="_blank" rel="noopener"><?php esc_html_e('Privacy policy', 'bisclet'); ?></a><?php endif; ?>
                    <?php if ($s['consent_url']) : ?><a href="<?php echo esc_url($s['consent_url']); ?>" target="_blank" rel="noopener"><?php esc_html_e('Consent statement', 'bisclet'); ?></a><?php endif; ?>
                </div>
                <p class="bisclet-status" role="status" aria-live="polite"></p>
            </section>
        </div>
        <?php
    }
}
