<?php

// Deleted from the Plugins screen: the payment method's settings go (the
// secret key with them). Orders keep their notes and Orboni's session ids,
// which are the site's records.
defined('WP_UNINSTALL_PLUGIN') || exit;

delete_option('learn_press_orboni');

wp_unschedule_hook('orboni_learnpress_check_order');
