<?php
/**
 * Plugin Name: Bisclet
 * Description: Offer cookie choices, keep a local consent journal, and load optional analytics after the visitor agrees.
 * Version: 0.1.4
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
define('BISCLET_VERSION', '0.1.4');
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
add_action('plugins_loaded', array('Bisclet', 'boot'));
