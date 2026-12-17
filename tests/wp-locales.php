<?php
// Run on a disposable installation with Bisclet active and the Russian core language pack installed.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = getenv('BISCLET_WP_ROOT');
if (!$root || !is_file($root . '/wp-load.php')) { fwrite(STDERR, "Set BISCLET_WP_ROOT.\n"); exit(1); }
require $root . '/wp-load.php';

function expect_value($expected, $actual, string $label): void {
    if ($expected !== $actual) { throw new RuntimeException($label); }
}
if (!in_array('ru_RU', get_available_languages(), true)) { throw new RuntimeException('Install the Russian core language pack first.'); }
$settings = array('counter' => '42');
add_filter('pre_option_bisclet_settings', static function () use (&$settings) { return $settings; });
foreach (array('ru_RU', 'en_US') as $expectedLocale) {
    $switched = get_locale() !== $expectedLocale;
    if ($switched && !switch_to_locale($expectedLocale)) { throw new RuntimeException('Could not switch to ' . $expectedLocale); }
    $ru = 'ru_RU' === $expectedLocale;
    $title = $ru ? 'Настройки cookie' : 'Cookie settings';
    expect_value($title, Bisclet::settings()['title'], 'Banner title in ' . $expectedLocale);
    $settings['metrica_notice'] = true;
    expect_value($ru ? 'Мы используем печеньки.' : 'We use cookies.', Bisclet::conditions()['text'], 'Notice in ' . $expectedLocale);
    unset($settings['metrica_notice']);
    expect_value(true, str_contains(Bisclet::shortcode(), $title), 'Footer button in ' . $expectedLocale);
    expect_value($ru ? 'Выбор сохранён.' : 'Your choice has been saved.', Bisclet::config()['messages']['saved'], 'Browser messages in ' . $expectedLocale);
    expect_value(false, isset(Bisclet_Admin::sanitize(array('retention' => 80))['title']), 'Saving journal options must preserve locale-aware defaults');
    $settings['title'] = 'Custom heading';
    expect_value('Custom heading', Bisclet::settings()['title'], 'Preserve administrator-provided text');
    unset($settings['title']);
    if ($ru) {
        foreach (array(false, true) as $clickmap) {
            foreach (array(false, true) as $links) {
                $settings['clickmap'] = $clickmap; $settings['track_links'] = $links;
                $conditions = Bisclet::conditions();
                $legacy = $conditions;
                $legacy['services']['metrica']['name'] = 'Яндекс Метрика';
                $legacy['services']['metrica']['purpose'] = 'Статистика посещений сайта' . ($clickmap ? ', карта кликов' : '') . ($links ? ', переходы по ссылкам' : '');
                expect_value(Bisclet::consent_revision($legacy), Bisclet::consent_revision($conditions), 'Preserve the 0.1.3 Russian consent revision');
            }
        }
    }
    echo "PASS locale $expectedLocale\n";
    if ($switched) { restore_previous_locale(); }
}
