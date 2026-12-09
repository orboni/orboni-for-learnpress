<?php

// Deleted from the Plugins screen: the payment method's settings go (the
// secret key with them). Orders keep their notes and Orboni's session ids,
// which are the site's records.
defined('WP_UNINSTALL_PLUGIN') || exit;

delete_option('learn_press_orboni');

wp_unschedule_hook('orboni_learnpress_check_order');
wp_unschedule_hook('orboni_learnpress_close_kept');

// What a request kept for a read-back to close, and the locks an interrupted one left. The orders keep their other meta.
delete_post_meta_by_key('_orboni_close');
global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the locks are kept outside the options' cache.
$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like('orboni_learnpress_lock_').'%'));
