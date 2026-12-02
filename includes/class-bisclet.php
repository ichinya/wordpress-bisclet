<?php
defined('ABSPATH') || exit;

final class Bisclet {
    private static bool $preview = false;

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
        add_action('wp_enqueue_scripts', array(__CLASS__, 'assets'), 1);
        add_action('wp_footer', array(__CLASS__, 'markup'), 5);
        add_shortcode('bisclet_settings', array(__CLASS__, 'shortcode'));
        if (is_admin()) { Bisclet_Admin::boot(); }
    }

    public static function defaults(): array {
        return array(
            'title' => 'Настройки cookie',
            'text' => 'Мы используем необходимые cookie для работы сайта. Дополнительные сервисы подключаются только с вашего разрешения. Вы можете изменить решение в любое время.',
            'notice_revision' => '1', 'policy_revision' => '1',
            'policy_url' => '', 'consent_url' => '', 'policy_text' => '', 'consent_text' => '',
            'days' => 180, 'retention' => 365, 'color' => '#25634a', 'position' => 'bottom',
            'counter' => '', 'track_links' => false, 'clickmap' => false,
        );
    }

    public static function settings(): array {
        return array_merge(self::defaults(), (array) get_option('bisclet_settings', array()));
    }

    public static function services(): array {
        $s = self::settings();
        $services = array();
        if (preg_match('/^[1-9][0-9]{0,14}$/D', (string) $s['counter'])) {
            $services['metrica'] = array(
                'id' => 'metrica', 'name' => 'Яндекс Метрика', 'category' => 'analytics',
                'purpose' => 'Статистика посещений сайта' . ($s['clickmap'] ? ', карта кликов' : '') . ($s['track_links'] ? ', переходы по ссылкам' : ''),
                'domains' => array('mc.yandex.ru', 'mc.yandex.com'),
                'cookies' => array('_ym_*', 'yabs-sid'), 'storage' => array('_ym*'),
                'revision' => '1', 'stop' => 'destruct + reload',
                'config' => array('counter' => (string) $s['counter'], 'clickmap' => (bool) $s['clickmap'], 'trackLinks' => (bool) $s['track_links']),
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
        return array(
            'title' => $s['title'], 'text' => $s['text'],
            'notice_revision' => $s['notice_revision'], 'policy_revision' => $s['policy_revision'],
            'policy_url' => $s['policy_url'], 'consent_url' => $s['consent_url'],
            'policy_text' => $s['policy_text'], 'consent_text' => $s['consent_text'],
            'days' => (int) $s['days'], 'locale' => get_locale(), 'services' => self::services(),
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

    public static function config(): array {
        $conditions = self::conditions();
        return array(
            'endpoint' => rest_url('bisclet/v1/decision'), 'revision' => self::revision($conditions),
            'consentRevision' => self::consent_revision($conditions),
            'days' => $conditions['days'], 'locale' => $conditions['locale'],
            'services' => array_values($conditions['services']), 'documentsReady' => (bool) self::documents_ready(),
            'storageKey' => 'bisclet:' . substr(hash('sha256', home_url('/')), 0, 12),
            'preview' => self::$preview,
        );
    }

    public static function prepare_preview(): void {
        if (!isset($_GET['bisclet_preview'])) { return; }
        nocache_headers();
        $nonce = is_string($_GET['bisclet_preview']) ? sanitize_text_field(wp_unslash($_GET['bisclet_preview'])) : '';
        if (!current_user_can('manage_options') || !wp_verify_nonce($nonce, 'bisclet_preview')) {
            wp_die(esc_html__('Откройте новую ссылку предпросмотра из настроек плагина.', 'bisclet'), '', array('response' => 403));
        }
        self::$preview = true;
    }

    public static function assets(): void {
        if (is_feed() || is_trackback()) { return; }
        wp_enqueue_style('bisclet', plugins_url('assets/consent.css', BISCLET_FILE), array(), BISCLET_VERSION);
        wp_enqueue_script('bisclet', plugins_url('assets/consent.js', BISCLET_FILE), array(), BISCLET_VERSION, array('in_footer' => true, 'strategy' => 'defer'));
        // Public HTML is cacheable. The signed administrator preview sends no-cache headers.
        wp_add_inline_script('bisclet', 'window.BiscletConfig=' . wp_json_encode(self::config(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';', 'before');
        do_action('bisclet_enqueue_adapters');
    }

    public static function shortcode(): string {
        return '<button type="button" class="bisclet-open" data-bisclet-open>Настройки cookie</button>';
    }

    public static function markup(): void {
        if (is_feed() || is_trackback()) { return; }
        $s = self::settings(); $services = self::services();
        ?>
        <div id="bisclet" class="bisclet bisclet-<?php echo esc_attr($s['position']); ?>" style="--bisclet-accent:<?php echo esc_attr($s['color']); ?>" hidden>
            <section class="bisclet-panel" role="region" aria-labelledby="bisclet-title">
                <div class="bisclet-heading"><span class="bisclet-mark" aria-hidden="true">◌</span><h2 id="bisclet-title"><?php echo esc_html($s['title']); ?></h2><button type="button" data-bisclet-close aria-label="Закрыть настройки">×</button></div>
                <p><?php echo esc_html($s['text']); ?></p>
                <div id="bisclet-details" hidden>
                    <div class="bisclet-category"><label><input type="checkbox" checked disabled> <strong>Необходимые</strong></label><p>Работа сайта, вход в аккаунт и сохранение вашего выбора. Всегда включены.</p></div>
                    <?php foreach (array('analytics' => 'Аналитика', 'marketing' => 'Маркетинг') as $category => $label) :
                        $members = array_filter($services, static fn($item) => $item['category'] === $category);
                        if (!$members) { continue; } ?>
                        <div class="bisclet-category"><label><input type="checkbox" data-bisclet-category="<?php echo esc_attr($category); ?>"> <strong><?php echo esc_html($label); ?></strong></label>
                            <ul><?php foreach ($members as $service) : ?><li><strong><?php echo esc_html($service['name']); ?></strong> — <?php echo esc_html($service['purpose']); ?></li><?php endforeach; ?></ul>
                        </div>
                    <?php endforeach; ?>
                    <button type="button" data-bisclet-save>Сохранить выбор</button>
                    <button type="button" data-bisclet-revoke>Отозвать разрешение</button>
                </div>
                <div class="bisclet-actions"><button type="button" data-bisclet-deny>Только необходимые</button><button type="button" data-bisclet-customize aria-controls="bisclet-details" aria-expanded="false">Настроить</button><button type="button" class="bisclet-primary" data-bisclet-allow>Разрешить все</button></div>
                <div class="bisclet-documents">
                    <?php if ($s['policy_url']) : ?><a href="<?php echo esc_url($s['policy_url']); ?>" target="_blank" rel="noopener">Политика конфиденциальности</a><?php endif; ?>
                    <?php if ($s['consent_url']) : ?><a href="<?php echo esc_url($s['consent_url']); ?>" target="_blank" rel="noopener">Текст согласия</a><?php endif; ?>
                </div>
                <p class="bisclet-status" role="status" aria-live="polite"></p>
            </section>
        </div>
        <div class="bisclet-footer"><?php echo wp_kses(self::shortcode(), array('button' => array('type' => true, 'class' => true, 'data-bisclet-open' => true))); ?></div>
        <?php
    }
}
