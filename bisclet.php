<?php
/**
 * Plugin Name: Bisclet
 * Description: Offer cookie choices, keep a local consent journal, and manage Yandex Metrica.
 * Version: 0.1.5
 * Requires at least: 6.5
 * Requires PHP: 8.0
 * Author: Ichi
 * Author URI: https://profiles.wordpress.org/ichi-nya/
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: bisclet
 * Domain Path: /languages
 */

defined('ABSPATH') || exit;
define('BISCLET_VERSION', '0.1.5');
define('BISCLET_FILE', __FILE__);
require_once __DIR__ . '/includes/class-bisclet.php';
require_once __DIR__ . '/includes/class-bisclet-entry.php';
require_once __DIR__ . '/includes/class-bisclet-journal.php';
require_once __DIR__ . '/includes/class-bisclet-admin.php';
register_activation_hook(__FILE__, array('Bisclet_Journal', 'install'));
register_deactivation_hook(__FILE__, static function () { wp_clear_scheduled_hook('bisclet_cleanup'); });
// Register bundled catalogs before WordPress first needs a translated string.
add_action('init', static function () {
    load_plugin_textdomain('bisclet', false, dirname(plugin_basename(BISCLET_FILE)) . '/languages');
}, 0);
// WordPress may still have the previous release's language pack installed.
add_filter('gettext_bisclet', static function ($translation, $text) {
    if ($translation !== $text || determine_locale() !== 'ru_RU') { return $translation; }
    static $messages;
    $messages ??= (require __DIR__ . '/languages/bisclet-ru_RU.l10n.php')['messages'];
    return $messages[$text] ?? $translation;
}, 5, 2);
add_action('plugins_loaded', array('Bisclet', 'boot'));
