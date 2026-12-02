<?php

/**
 * Plugin Name:       Orboni for LearnPress
 * Plugin URI:        https://orboni.com/docs/learnpress
 * Description:       Sell courses for crypto — USDT, USDC, BTC, ETH and more — paid straight to your own wallets. A payment method for LearnPress's checkout; Orboni never holds your money.
 * Version:           1.0.0
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Requires Plugins:  learnpress
 * Author:            Orboni
 * Author URI:        https://orboni.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       orboni-for-learnpress
 */
defined('ABSPATH') || exit;

define('ORBONI_LP_VERSION', '1.0.0');
define('ORBONI_LP_FILE', __FILE__);
define('ORBONI_LP_DIR', plugin_dir_path(__FILE__));
define('ORBONI_LP_URL', plugin_dir_url(__FILE__));

/**
 * The LearnPress this is written against: the first that ends the enrolment
 * of an order marked Refunded and gives a cancelled enrolment back when its
 * order is completed again.
 */
define('ORBONI_LP_MIN_LEARNPRESS', '4.4.0');

/** The plugin's classes, loaded when first named. The gateway extends LearnPress's own, so it is named only once LearnPress is there. */
spl_autoload_register(static function ($class) {
    if (strpos($class, 'Orboni_LP_') !== 0) {
        return;
    }
    $file = ORBONI_LP_DIR.'includes/class-'.str_replace('_', '-', strtolower($class)).'.php';
    if (is_readable($file)) {
        require_once $file;
    }
});

// LearnPress builds its list of payment methods on `init`; this is earlier.
add_action('plugins_loaded', 'orboni_lp_init');

/** Hooks in once LearnPress 4.4.0 or later is there. */
function orboni_lp_init()
{
    if (! defined('LEARNPRESS_VERSION') || ! class_exists('LP_Gateway_Abstract') || version_compare(LEARNPRESS_VERSION, ORBONI_LP_MIN_LEARNPRESS, '<')) {
        add_action('admin_notices', 'orboni_lp_missing_notice');

        return;
    }

    Orboni_LP_Plugin::register();
}

/** Shown on the Plugins screen only, to whoever can activate plugins, while LearnPress is missing or older than 4.4.0. */
function orboni_lp_missing_notice()
{
    $screen = function_exists('get_current_screen') ? get_current_screen() : null;
    if (! $screen || $screen->id !== 'plugins' || ! current_user_can('activate_plugins')) {
        return;
    }

    echo '<div class="notice notice-warning"><p>'.esc_html(sprintf(
        /* translators: %s: the least LearnPress version, e.g. 4.4.0 */
        __('Orboni for LearnPress needs LearnPress %s or later, active.', 'orboni-for-learnpress'),
        ORBONI_LP_MIN_LEARNPRESS
    )).'</p></div>';
}

add_filter('plugin_action_links_'.plugin_basename(__FILE__), static function ($links) {
    $url = admin_url('admin.php?page=learn-press-settings&tab=payments&section=orboni');
    array_unshift($links, '<a href="'.esc_url($url).'">'.esc_html__('Settings', 'orboni-for-learnpress').'</a>');

    return $links;
});
