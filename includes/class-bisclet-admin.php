<?php
defined('ABSPATH') || exit;

final class Bisclet_Admin {
    public static function boot(): void {
        add_action('admin_menu', static function () {
            add_options_page('Печеньки', 'Печеньки', 'manage_options', 'bisclet', array(__CLASS__, 'page'));
        });
        add_action('admin_init', static function () {
            register_setting('bisclet', 'bisclet_settings', array('type' => 'array', 'sanitize_callback' => array(__CLASS__, 'sanitize')));
            $settings = Bisclet::settings();
            /* translators: 1: browser choice lifetime in days, 2: journal retention in days. */
            $privacy = sprintf(__('Мы сохраняем ваш выбор cookie в браузере на %1$d дней. Журнал сайта хранит случайный идентификатор, выбор категорий, время и версию условий в течение %2$d дней. Вы можете изменить решение через кнопку «Настройки cookie».', 'bisclet'), $settings['days'], $settings['retention']);
            if (!empty($settings['counter'])) {
                $privacy .= ' ' . __('После разрешения аналитики браузер подключается к Яндекс Метрике. Сервис может получить адрес страницы, источник перехода, IP-адрес, сведения о браузере и идентификаторы cookie для статистики посещений.', 'bisclet');
            }
            wp_add_privacy_policy_content('Bisclet', wpautop(esc_html($privacy)));
        });
        add_action('admin_post_bisclet_export', array(__CLASS__, 'export'));
        add_filter('plugin_action_links_' . plugin_basename(BISCLET_FILE), static function ($links) {
            array_unshift($links, '<a href="' . esc_url(admin_url('options-general.php?page=bisclet')) . '">Настройки</a>');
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
        if (isset($input['counter'])) {
            $counter = is_scalar($input['counter']) ? trim((string) $input['counter']) : '';
            if ($counter === '' || preg_match('/^[1-9][0-9]{0,14}$/D', $counter)) { $out['counter'] = $counter; }
            else { add_settings_error('bisclet', 'counter', 'Номер счётчика должен содержать от 1 до 15 цифр и не начинаться с нуля.'); }
            $out['clickmap'] = !empty($input['clickmap']); $out['track_links'] = !empty($input['track_links']);
        }
        if (!$out['title']) { $out['title'] = Bisclet::defaults()['title']; }
        foreach (array('notice_revision', 'policy_revision') as $field) { if (!$out[$field]) { $out[$field] = '1'; } }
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
        echo '<div class="wrap"><h1>Печеньки <small>Bisclet ' . esc_html(BISCLET_VERSION) . '</small></h1><p>Локальное управление согласием и подключениями сайта.</p>';
        settings_errors();
        if (function_exists('liliadna_fox_consent_enabled') && liliadna_fox_consent_enabled()) {
            echo '<div class="notice notice-warning inline"><p>В теме liliadna-fox включён собственный обязательный экран согласия. Он не выводит хуки баннера и ограничивает REST для посетителей без старого согласия. Для отдельного внедрения Печенек сначала согласуйте замену старого cookie-механизма; проверку возраста 18+ настраивают отдельно.</p></div>';
        }
        $htaccess = ABSPATH . '.htaccess';
        if (is_readable($htaccess) && strpos((string) file_get_contents($htaccess, false, null, 0, 131072), 'liliadna_access_test') !== false) {
            echo '<div class="notice notice-warning inline"><p>В .htaccess обнаружен тестовый переход на consent-test.html по cookie liliadna_access_test. Он выполняется до WordPress и может скрывать баннер и REST-маршрут плагина.</p></div>';
        }
        if (!Bisclet::documents_ready()) { echo '<div class="notice notice-warning inline"><p>Укажите разные ссылки на политику и согласие и сохраните полные тексты обоих документов. До этого разрешение дополнительных сервисов недоступно.</p></div>'; }
        echo '<nav class="nav-tab-wrapper">';
        foreach (array('banner' => 'Баннер и документы', 'services' => 'Сервисы', 'journal' => 'Журнал') as $key => $label) {
            echo '<a class="nav-tab' . ($tab === $key ? ' nav-tab-active' : '') . '" href="' . esc_url(admin_url('options-general.php?page=bisclet&tab=' . $key)) . '">' . esc_html($label) . '</a>';
        }
        echo '</nav>';
        if ($tab === 'journal') { self::journal(); echo '</div>'; return; }
        echo '<form method="post" action="options.php">'; settings_fields('bisclet');
        echo '<table class="form-table" role="presentation">';
        if ($tab === 'banner') {
            self::input('title', 'Заголовок'); self::input('text', 'Текст баннера', 'textarea');
            self::input('color', 'Цвет кнопки', 'color');
            echo '<tr><th>Расположение</th><td><select name="bisclet_settings[position]"><option value="bottom"' . selected(Bisclet::settings()['position'], 'bottom', false) . '>Снизу</option><option value="top"' . selected(Bisclet::settings()['position'], 'top', false) . '>Сверху</option></select></td></tr>';
            self::input('days', 'Срок выбора, дней', 'number');
            self::input('policy_url', 'Ссылка на политику', 'url'); self::input('consent_url', 'Ссылка на отдельное согласие', 'url');
            self::input('policy_text', 'Полный текст политики', 'textarea'); self::input('consent_text', 'Полный текст согласия', 'textarea');
            self::input('notice_revision', 'Версия баннера и согласия'); self::input('policy_revision', 'Версия политики');
        } else {
            self::input('counter', 'Номер счётчика Метрики');
            foreach (array('clickmap' => 'Карта кликов', 'track_links' => 'Отслеживание переходов по ссылкам') as $key => $label) {
                echo '<tr><th>' . esc_html($label) . '</th><td><label><input type="checkbox" name="bisclet_settings[' . esc_attr($key) . ']" value="1"' . checked(Bisclet::settings()[$key], true, false) . '> Включить после разрешения аналитики</label></td></tr>';
            }
        }
        echo '</table>';
        if ($tab === 'banner') { echo '<p>При существенном изменении целей или документов увеличьте соответствующую версию. Исправление опечатки или изменение цвета не сбрасывает выбор. Тексты документов в снимке должны совпадать с опубликованными по ссылкам.</p>'; }
        else { echo '<p>Вебвизор, электронная коммерция, рекламные дополнения и Яндекс Тег Менеджер не включаются этим адаптером. Настройки самого счётчика в кабинете Яндекса также требуют проверки.</p>'; }
        submit_button(); echo '</form>';
        if ($tab === 'banner') {
            $preview_url = add_query_arg('bisclet_preview', wp_create_nonce('bisclet_preview'), home_url('/'));
            echo '<h2>Предпросмотр</h2><p>Откроется сохранённый вариант баннера на сайте. Предпросмотр не сохраняет решения и не загружает управляемые сервисы.</p><a class="button" href="' . esc_url($preview_url) . '" target="_blank" rel="noopener">Посмотреть баннер</a>';
            echo '<p>Ссылка изменения выбора добавляется в подвал автоматически. Для своего расположения используйте шорткод <code>[bisclet_settings]</code>.</p>';
        } else { self::services(); }
        echo '</div>';
    }

    private static function services(): void {
        echo '<h2>Управляемые подключения</h2><table class="widefat striped"><thead><tr><th>Сервис</th><th>Категория и цель</th><th>Домены</th><th>Остановка</th></tr></thead><tbody>';
        foreach (Bisclet::services() as $service) {
            echo '<tr><td>' . esc_html($service['name']) . '<br><code>' . esc_html($service['id']) . '</code></td><td>' . esc_html($service['category'] . ': ' . $service['purpose']) . '</td><td>' . esc_html(implode(', ', $service['domains'])) . '</td><td>' . esc_html($service['stop']) . '</td></tr>';
        }
        if (!Bisclet::services()) { echo '<tr><td colspan="4">Дополнительные сервисы не настроены.</td></tr>'; }
        echo '</tbody></table><h2>Диагностика</h2><p>Проверяются известные сигнатуры Метрики, Google и VK в активной теме, виджетах и обычных плагинах. Результат — повод проверить источник; это не полный аудит сайта или содержимого GTM.</p>';
        $conflicts = self::conflicts();
        if (!$conflicts) { echo '<p>Известные сигнатуры в проверенных источниках не обнаружены. Для проверки браузера откройте сайт и вызовите <code>Bisclet.diagnostics()</code>.</p>'; }
        else { echo '<ul>'; foreach ($conflicts as $source) { echo '<li><code>' . esc_html($source) . '</code></li>'; } echo '</ul><p>Удалите дублирующие подключения из указанных источников. Плагин управляет только своим реестром.</p>'; }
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
            } catch (UnexpectedValueException $error) { $found[] = 'Источник недоступен для проверки: ' . basename($root); }
        }
        $widgets = wp_json_encode(array(get_option('widget_text'), get_option('widget_custom_html')));
        if (preg_match('~mc\.yandex|googletagmanager|google-analytics|VK\.Retargeting~i', $widgets)) { $found[] = 'Виджеты: текст или HTML'; }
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
        echo '<form method="get"><input type="hidden" name="page" value="bisclet"><input type="hidden" name="tab" value="journal"><p><label>Идентификатор согласия <input class="regular-text" name="consent_id" value="' . esc_attr($search ?? '') . '"></label> <button class="button">Найти</button></p></form>';
        if (null === $search) {
            echo '<div class="notice notice-error inline"><p>' . esc_html__('Введите идентификатор согласия из журнала.', 'bisclet') . '</p></div>';
            return;
        }
        $rows = Bisclet_Journal::page($search, $page);
        echo '<form method="post" action="options.php">'; settings_fields('bisclet');
        echo '<table class="form-table">'; self::input('retention', 'Хранить журнал, дней', 'number'); echo '</table>'; submit_button('Сохранить срок хранения'); echo '</form>';
        echo '<p>Сначала показаны последние решения по часам браузера (UTC). Для старых записей используется время получения сервером. CSV сохраняет порядок поступления и содержит обе даты.</p>';
        echo '<p>WP-Cron удаляет до 500 просроченных решений за один запуск. Снимки сохраняются до удаления последней связанной записи.</p>';
        $export = wp_nonce_url(admin_url('admin-post.php?action=bisclet_export&consent_id=' . rawurlencode($search)), 'bisclet_export');
        echo '<p><a class="button" href="' . esc_url($export) . '">Экспорт CSV с условиями</a></p><table class="widefat striped"><thead><tr><th>Выбор / получение, UTC</th><th>Решение</th><th>Категории</th><th>Идентификаторы</th><th>Условия</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            $snapshot = $row->snapshot;
            echo '<tr><td>' . esc_html($row->decision_timestamp ?? '—') . '<br>' . esc_html($row->server_timestamp) . '</td><td>' . esc_html($row->action) . '</td><td><code>' . esc_html($row->categories) . '</code></td><td>Согласие: <code>' . esc_html($row->consent_id) . '</code><br>Событие: <code>' . esc_html($row->event_id) . '</code></td><td><details><summary>' . esc_html(substr($row->revision, 0, 12)) . '</summary><pre style="white-space:pre-wrap;max-width:600px;max-height:350px;overflow:auto">' . esc_html(wp_json_encode(json_decode($snapshot ?: '{}'), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '</pre></details></td></tr>';
        }
        if (!$rows) { echo '<tr><td colspan="5">Решений пока нет.</td></tr>'; }
        echo '</tbody></table><p>';
        if ($page > 1) { echo '<a class="button" href="' . esc_url(add_query_arg('paged', $page - 1)) . '">← Предыдущие</a> '; }
        if (count($rows) === 50) { echo '<a class="button" href="' . esc_url(add_query_arg('paged', $page + 1)) . '">Следующие →</a>'; }
        echo '</p>';
    }

    public static function csv_cell($value): string {
        $value = (string) $value;
        return preg_match('/^[\s]*[=+@-]/u', $value) ? "'" . $value : $value;
    }

    public static function export(): void {
        if (!current_user_can('manage_options')) { wp_die('Нет доступа.', '', array('response' => 403)); }
        check_admin_referer('bisclet_export');
        $search = self::consent_filter();
        if (null === $search) {
            wp_die(esc_html__('Введите идентификатор согласия из журнала.', 'bisclet'), '', array('response' => 400));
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
