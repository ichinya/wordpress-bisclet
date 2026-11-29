<?php
/**
 * Plugin Name: Печеньки — Bisclet
 * Plugin URI: https://github.com/ichinya/wordpress-bisclet
 * Description: Локальное управление согласием: категории cookie, отложенная Метрика, отзыв и журнал версий условий.
 * Version: 0.1.1
 * Requires at least: 6.5
 * Requires PHP: 8.0
 * Author: ichinya
 * License: GPL-2.0-or-later
 * Text Domain: bisclet
 */

defined('ABSPATH') || exit;
define('BISCLET_VERSION', '0.1.1');
define('BISCLET_FILE', __FILE__);
require_once __DIR__ . '/includes/class-bisclet.php';
require_once __DIR__ . '/includes/class-bisclet-journal.php';
require_once __DIR__ . '/includes/class-bisclet-admin.php';
register_activation_hook(__FILE__, array('Bisclet_Journal', 'install'));
register_deactivation_hook(__FILE__, static function () { wp_clear_scheduled_hook('bisclet_cleanup'); });
add_action('plugins_loaded', array('Bisclet', 'boot'));
