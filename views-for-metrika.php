<?php
/**
 * Plugin Name:       Views for Metrika
 * Plugin URI:        https://github.com/sysblok/views-for-metrika
 * Description:       Yandex Metrika pageviews in wp-admin: a sortable views column for every entry and a dashboard of top pages and search phrases.
 * Version:           0.1.1
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Author:            Sysblok
 * Author URI:        https://sysblok.ru
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       views-for-metrika
 * Domain Path:       /languages
 */

namespace ViewsForMetrika;

defined('ABSPATH') || exit;

const VERSION = '0.1.1';
const FILE    = __FILE__;
const SLUG    = 'views-for-metrika';

foreach (array('settings', 'crypto', 'api', 'auth', 'mapper', 'sync', 'column', 'dashboard', 'admin') as $name) {
    require_once __DIR__ . "/includes/class-$name.php";
}

register_activation_hook(__FILE__, array(Sync::class, 'schedule'));
register_deactivation_hook(__FILE__, array(Sync::class, 'unschedule'));

add_action('init', function () {
    load_plugin_textdomain('views-for-metrika', false, dirname(plugin_basename(FILE)) . '/languages');
});

Sync::register();
Column::register();
Dashboard::register();
Admin::register();
