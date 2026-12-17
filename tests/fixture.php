<?php
// Browser fixture: no WordPress database or external services are used.
if (PHP_SAPI !== 'cli-server') { http_response_code(404); exit; }
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (in_array($path, array('/assets/consent.js', '/assets/consent.css'), true)) {
    header('Content-Type: ' . (str_ends_with($path, '.js') ? 'text/javascript' : 'text/css'));
    readfile(dirname(__DIR__) . $path); exit;
}
if ($path === '/decision') {
    $data = json_decode(file_get_contents('php://input'), true);
    header('Content-Type: application/json');
    echo json_encode(array('event_id' => $data['event_id'], 'revision' => $data['revision'], 'recorded' => true, 'expires_at' => time() + 180 * 86400)); exit;
}
define('ABSPATH', __DIR__);
function is_feed() { return false; }
function is_trackback() { return false; }
function get_option($key, $default = false) {
    return $key === 'bisclet_settings' && isset($_GET['notice']) ? array('metrica_notice' => true) : $default;
}
function apply_filters($name, $value) {
    if ($name === 'bisclet_server_choice_required') { return isset($_GET['reader']); }
    if ($name === 'bisclet_services') {
        if (isset($_GET['otheranalytics'])) {
            return array('analytics' => array('id' => 'analytics', 'name' => 'Другие счётчики статистики', 'category' => 'analytics', 'purpose' => 'Статистика посещений сайта', 'revision' => '1', 'stop' => 'reload'));
        }
        if (!isset($_GET['onlymarketing'])) {
            $value['metrica'] = array('name' => 'Яндекс Метрика', 'category' => 'analytics', 'purpose' => 'Статистика посещений', 'revision' => '1', 'domains' => array('mc.yandex.ru'), 'cookies' => array('_ym_*'), 'storage' => array('_ym*'), 'config' => array('counter' => '12345678'));
        }
        if (isset($_GET['single'])) { return $value; }
        $value['ads'] = array('name' => 'Тестовая реклама', 'category' => 'marketing', 'purpose' => 'Рекламные измерения', 'revision' => '1');
    }
    return $value;
}
function esc_attr($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
function esc_html($s) { return esc_attr($s); }
function __($s, $domain) {
    static $messages;
    $messages ??= (require dirname(__DIR__) . '/languages/bisclet-ru_RU.l10n.php')['messages'];
    return $messages[$s] ?? $s;
}
function esc_html__($s, $domain) { return esc_html(__($s, $domain)); }
function esc_html_e($s, $domain) { echo esc_html__($s, $domain); }
function esc_attr_e($s, $domain) { echo esc_attr(__($s, $domain)); }
function esc_url($s) { return esc_attr($s); }
function do_action($name) {}
require_once dirname(__DIR__) . '/includes/class-bisclet.php';
?>
<!doctype html><html lang="ru"><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Bisclet test</title><link rel="stylesheet" href="/assets/consent.css"><main><h1>Сайт работает без аналитики</h1><a href="/next">Другая страница</a></main>
<?php Bisclet::markup(); Bisclet::footer_button(); ?>
<script>
window.BiscletConfig={ messages:<?php echo json_encode(Bisclet::messages(), JSON_HEX_TAG); ?>, endpoint:'/decision', revision:'a'.repeat(64), consentRevision:'b'.repeat(64), days:180, locale:'ru_RU', storageKey:'bisclet-test', documentsReady:<?php echo isset($_GET['nodocs']) ? 'false' : 'true'; ?>, preview:<?php echo isset($_GET['preview']) ? 'true' : 'false'; ?>,
metricaNotice:<?php echo json_encode(Bisclet::metrica_notice(Bisclet::services())); ?>,
readerRequired:<?php echo json_encode(isset($_GET['reader'])); ?>,
services:<?php echo json_encode(array_values(Bisclet::services()), JSON_UNESCAPED_UNICODE); ?> };
</script><script src="/assets/consent.js" defer></script></html>
