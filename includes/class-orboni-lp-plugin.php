<?php

defined('ABSPATH') || exit;

/**
 * The payment method in LearnPress: registered among its payment methods,
 * the three addresses an order's student is sent to (back from Orboni's
 * payment page once paid, by its back link, and "Pay with crypto" for an
 * order still waiting), the lines on LearnPress's order page and in the
 * profile's orders, and the notices on the method's settings.
 *
 * LearnPress's checkout does not take an unpaid order up again by itself
 * (4.5's makes a new one each time); an order left unpaid is paid again by
 * its own "Pay with crypto" link, which opens its payment page (the same
 * one while it is open). LearnPress's own Cancel is kept from an order
 * while its page is open or money for it arrived, and reads the order's
 * pages back first while Orboni may still take a late payment on them.
 */
class Orboni_LP_Plugin
{
    /** The query argument of the return, back and pay addresses. */
    public const ACTION_ARG = 'orboni-learnpress';

    /** What LearnPress's order page tells the student after one of them. */
    public const NOTICE_ARG = 'orboni-learnpress-notice';

    /** Orboni puts the page's id in its place in the return and back addresses. */
    public const SESSION_PLACEHOLDER = '{CHECKOUT_SESSION_ID}';

    /** The notices it shows: its own, and the gateway's refusals. */
    private const NOTICES = ['cancelled', 'left_open', 'expired', 'coin_wait', 'checking', 'moving', 'short', 'part_paid', 'unavailable', 'minimum', 'minimum_usd', 'amount', 'currency', 'subscription', 'closed'];

    public static function register()
    {
        add_filter('learn-press/payment-methods', [self::class, 'add_gateway']);
        add_action('template_redirect', [self::class, 'on_return'], 1);
        add_action('learn-press/order/after-received-order-message', [self::class, 'order_page_line']);
        add_filter('learn-press/profile-order-actions', [self::class, 'profile_actions'], 10, 2);
        add_filter('learn-press/order-cancel-url', [self::class, 'cancel_url'], 10, 2);
        // Before LearnPress's own Cancel, which runs on `init` at 10 and asks nothing of the link's filter.
        add_action('init', [self::class, 'refuse_cancel'], 9);
        add_action('admin_notices', [self::class, 'settings_notices']);

        Orboni_LP_Settings::register();
        Orboni_LP_Orders::register();
        Orboni_LP_Webhook::register();
        Orboni_LP_Admin::register();
    }

    /** @param  array<string, string|object>  $gateways */
    public static function add_gateway($gateways)
    {
        $gateways = is_array($gateways) ? $gateways : [];
        $gateways[Orboni_LP_Settings::ID] = Orboni_LP_Gateway::class;

        return $gateways;
    }

    /**
     * Where Orboni's payment page sends the student (`return` once paid,
     * `cancel` by its back link), with the page's id; and the order's `pay`
     * link.
     */
    public static function return_url($order_id, $action, $session = '')
    {
        $url = add_query_arg([
            self::ACTION_ARG => $action,
            'order' => (int) $order_id,
            'key' => Orboni_LP_Orders::token($order_id),
        ], home_url('/'));

        // Added as it is: the placeholder's braces are what Orboni looks for.
        return $session !== '' ? $url.'&session='.$session : $url;
    }

    /**
     * The student back from the payment page, or paying an order again. The
     * page they come from (the order's current one when the address does not
     * name one of its own) is read and applied first, so the order is right
     * even before the webhook comes, or without one; then: paid →
     * LearnPress's own page for the order; on its way → that page, saying
     * so; still open → the same payment page; ran out, or Orboni has no such
     * page → that page, with a link to pay again. By the page's back link
     * that page, and no other, is closed while nobody may be paying it (this
     * order's, open, nothing paid, within its time, no coin chosen on it).
     * Never a page money is on its way to (its "Cancel and go back" shows
     * while a payment confirms), nor one that ran out (its "Back to the
     * store", while a transfer sent at its last second may still come), nor
     * one with a coin chosen on it (the student may have sent from an
     * exchange), which is left open with a note: closed, that payment would
     * be held for review.
     */
    public static function on_return()
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- a link from Orboni's payment page or the order's own page; the order's random key checks it.
        if (! isset($_GET[self::ACTION_ARG], $_GET['order'], $_GET['key'])) {
            return;
        }
        $action = sanitize_key(wp_unslash($_GET[self::ACTION_ARG]));
        $order_id = absint(wp_unslash($_GET['order']));
        $key = sanitize_text_field(wp_unslash($_GET['key']));
        $from = isset($_GET['session']) ? sanitize_text_field(wp_unslash($_GET['session'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        if (! in_array($action, ['return', 'cancel', 'pay'], true)) {
            return;
        }

        nocache_headers();
        $order = Orboni_LP_Orders::get($order_id);
        $token = $order ? (string) Orboni_LP_Orders::meta($order_id, Orboni_LP_Orders::META_TOKEN) : '';
        if (! $order || $token === '' || ! hash_equals($token, $key)) {
            wp_safe_redirect(home_url('/'));
            exit;
        }

        if ($action === 'pay') {
            self::pay($order);
        }

        // The page the student left, when it is one of the order's own; otherwise its current one.
        $id = in_array($from, Orboni_LP_Orders::sessions($order_id), true) ? $from : (string) Orboni_LP_Orders::meta($order_id, Orboni_LP_Orders::META_SESSION);
        $secret = Orboni_LP_Settings::secret_key();
        $session = null;
        $result = '';
        $spared = false;
        if ($id !== '' && $secret !== '' && (self::open($order_id) || Orboni_LP_Orders::unfinished($order_id))) {
            $api = new Orboni_LP_Api($secret);
            [$result, $session] = Orboni_LP_Orders::sync($order_id, $id);
            if ($action === 'cancel' && $result === 'applied' && Orboni_LP_Orders::picking($order, $session)) {
                // An address was shown: the student may have sent to it from an exchange. Left open; said once.
                $spared = true;
                if (Orboni_LP_Orders::spare($order_id, $id)) {
                    Orboni_LP_Orders::note($order_id, sprintf(
                        /* translators: %s: Orboni checkout session id */
                        __('The student went back from the Orboni payment page %s after choosing a coin on it, so it was left open: they may have sent the payment from an exchange. A payment that arrives on it still completes this order.', 'orboni-for-learnpress'),
                        $id
                    ));
                }
            } elseif ($action === 'cancel' && $result === 'applied' && Orboni_LP_Orders::untouched($order, $session)) {
                // Nobody may be paying it: closed, so nothing arrives on it later.
                $closed = $api->expire_session($id);
                if (is_wp_error($closed)) {
                    Orboni_LP_Log::error(sprintf('Order %d: the student went back, but session %s could not be closed: %s', $order_id, $id, $closed->get_error_message()));
                } else {
                    // Paid in the meantime, it is answered as it is: the order follows that.
                    [$result, $read] = Orboni_LP_Orders::sync($order_id, $id);
                    $session = is_array($read) ? $read : $closed;
                    if (! empty($closed['closed_at'])) {
                        Orboni_LP_Orders::note($order_id, __('The student left the Orboni payment page by its back link; the page was closed.', 'orboni-for-learnpress'));
                    }
                }
            }
            if ($result === 'busy') {
                // The webhook is applying it: read only to tell the student.
                $read = $api->get_session($id);
                $result = is_wp_error($read) && Orboni_LP_Gateway::not_found($read) ? 'gone' : $result;
                $session = is_wp_error($read) ? null : $read;
            }
        }

        $order = Orboni_LP_Orders::get($order_id);
        if (! self::open($order_id)) {
            self::to_order_page($order);
        }
        if (is_array($session) && Orboni_LP_Gateway::money_moving($session)) {
            self::to_order_page($order, Orboni_LP_Gateway::covers($order, $session) ? 'moving' : 'short');
        }
        if (is_array($session) && Orboni_LP_Gateway::part_paid_closed($session)) {
            self::to_order_page($order, 'part_paid');
        }
        // Still open: the page they came from, never another.
        if ($action === 'return' && Orboni_LP_Gateway::reusable($session) && $session['id'] === $id) {
            if (Orboni_LP_Gateway::covers($order, $session)) {
                Orboni_LP_Gateway::redirect_to($session['url']);
            }
            // It asks less than the order comes to now: its "Pay with crypto" makes a page for what is due.
            self::to_order_page($order);
        }
        // Orboni could not be read: nothing is said to be paid or not. It has no such page
        // (`gone`): nothing can be paid on it, and the student is told as of a page that ran out.
        if (! is_array($session) && $result !== 'gone' && $id !== '' && $secret !== '') {
            self::to_order_page($order, 'checking');
        }

        if ($spared) {
            self::to_order_page($order, 'left_open');
        }

        // A page that ran out by itself before the student left it was not cancelled: it closed unpaid.
        $ran_out = is_array($session) && ($session['status'] ?? '') === 'expired' && empty($session['closed_at']);
        // A coin was chosen on it within the hour: a payment sent from an exchange may still arrive and complete the order.
        // Only for a page that asks what the order comes to now: a payment there completes it.
        if ($ran_out && ! empty($session['payment']) && (int) ($session['expires_at'] ?? 0) > time() - HOUR_IN_SECONDS && Orboni_LP_Gateway::covers($order, $session)) {
            self::to_order_page($order, 'coin_wait');
        }
        self::to_order_page($order, $action === 'cancel' && ! $ran_out ? 'cancelled' : 'expired');
    }

    /**
     * "Pay with crypto" on an order still waiting: its payment page, the one
     * open or a new one; or its page, saying why not.
     *
     * @param  LP_Order  $order
     */
    private static function pay($order)
    {
        if (self::open($order->get_id())) {
            $page = Orboni_LP_Gateway::payment_page($order);
            if (is_string($page)) {
                Orboni_LP_Gateway::redirect_to($page);
            }
            $code = (string) $page->get_error_code();
            self::to_order_page(Orboni_LP_Orders::get($order->get_id()), $code === 'paid' ? '' : $code);
        }

        self::to_order_page($order);
    }

    /** LearnPress's own page for the order, which its key opens to a guest too; with what to tell the student. @param  LP_Order  $order */
    private static function to_order_page($order, $notice = '')
    {
        $url = $order->get_checkout_order_received_url();
        if ($notice !== '') {
            $url = add_query_arg(self::NOTICE_ARG, $notice, $url);
        }
        wp_safe_redirect($url, 303);
        exit;
    }

    /** Waiting for its payment, as LearnPress has it. */
    private static function open($order_id)
    {
        return in_array(Orboni_LP_Orders::status($order_id), ['pending', 'processing'], true);
    }

    public static function on_its_way()
    {
        return __('Your payment is on its way. You will be enrolled as soon as the network confirms the transfer; you can close this page.', 'orboni-for-learnpress');
    }

    /**
     * A crypto order of the student's still waiting for its payment: its pay
     * link, or nothing while money is on its way.
     *
     * @return LP_Order|null
     */
    private static function payable($order_id)
    {
        $order = Orboni_LP_Orders::get($order_id);
        if (! $order || (string) Orboni_LP_Orders::meta($order_id, '_payment_method') !== Orboni_LP_Settings::ID || ! self::open($order_id)) {
            return null;
        }

        return (string) Orboni_LP_Orders::meta($order_id, Orboni_LP_Orders::META_TOKEN) !== '' ? $order : null;
    }

    /**
     * Under LearnPress's "Your order has been received", on its own page for
     * the order (opened by the order's key): what happened to the payment,
     * and a link to pay a waiting crypto order.
     *
     * @param  int  $order_id
     */
    public static function order_page_line($order_id)
    {
        $order_id = (int) $order_id;
        $order = self::payable($order_id);
        if (! $order) {
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which of the fixed notices to show, read only.
        $notice = isset($_GET[self::NOTICE_ARG]) ? sanitize_key(wp_unslash($_GET[self::NOTICE_ARG])) : '';
        $lines = [];
        if (in_array($notice, self::NOTICES, true)) {
            $lines[] = esc_html(self::notice($notice, $order));
        }

        if (Orboni_LP_Orders::waiting($order_id)) {
            // Never "you will be enrolled" for a payment on a page that asks less than the order comes to now.
            $covers = Orboni_LP_Gateway::waiting_covers($order);
            if (! in_array($notice, ['moving', 'short'], true)) {
                $lines[] = esc_html($covers ? self::on_its_way() : Orboni_LP_Gateway::refusal('short'));
            }
        } elseif (Orboni_LP_Orders::part_paid_closed($order_id)) {
            // No new page: the student would pay all of it again.
            if ($notice !== 'part_paid') {
                $lines[] = esc_html(Orboni_LP_Gateway::refusal('part_paid'));
            }
        } else {
            $lines[] = esc_html__('This order waits for its payment.', 'orboni-for-learnpress')
                .' <a href="'.esc_url(self::return_url($order_id, 'pay')).'">'.esc_html__('Pay with crypto', 'orboni-for-learnpress').'</a>';
        }

        echo '<div class="learn-press-message notice orboni-lp-notice"><p>'.implode('</p><p>', $lines).'</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- each line escaped above.
    }

    /** @param  LP_Order  $order */
    private static function notice($notice, $order)
    {
        switch ($notice) {
            case 'cancelled':
                return __('The crypto payment was cancelled. Your order is kept: pay it with crypto here, or buy the course again from its page to pay another way.', 'orboni-for-learnpress');

            case 'left_open':
                return __('The payment page was left open, since a coin was chosen on it: a payment sent to it still completes this order. To go back to it, pay with crypto here.', 'orboni-for-learnpress');

            case 'expired':
                return __('The payment page closed before a payment arrived. Your order is kept: pay it again here.', 'orboni-for-learnpress');

            case 'coin_wait':
                return __('The payment page closed before a payment arrived, but a coin was chosen on it: if you already sent the payment, it still completes this order once it arrives, so please wait for it before paying again.', 'orboni-for-learnpress');

            case 'checking':
                return __('Your payment could not be checked just now. If you paid, your order is completed by itself once the payment is confirmed; you can close this page.', 'orboni-for-learnpress');
        }

        return Orboni_LP_Gateway::refusal($notice, (string) $order->get_currency());
    }

    /**
     * In the profile's orders: "Pay with crypto" for a waiting crypto order,
     * or that its payment is on its way.
     *
     * @param  array<string, array<string, mixed>>  $actions
     * @param  int  $order_id
     * @return array<string, array<string, mixed>>
     */
    public static function profile_actions($actions, $order_id)
    {
        $order = self::payable($order_id);
        if (! $order || ! is_array($actions) || ! in_array(get_current_user_id(), $order->get_users(), true)) {
            return $actions;
        }

        if (Orboni_LP_Orders::waiting((int) $order_id) && ! Orboni_LP_Gateway::waiting_covers($order)) {
            $actions['orboni-pay'] = ['url' => '', 'text' => __('Payment short: please contact us', 'orboni-for-learnpress')];
        } elseif (Orboni_LP_Orders::waiting((int) $order_id)) {
            $actions['orboni-pay'] = ['url' => '', 'text' => __('Payment on its way', 'orboni-for-learnpress')];
        } elseif (Orboni_LP_Orders::part_paid_closed((int) $order_id)) {
            $actions['orboni-pay'] = ['url' => '', 'text' => __('Part paid: please contact us', 'orboni-for-learnpress')];
        } else {
            $actions['orboni-pay'] = ['url' => self::return_url($order_id, 'pay'), 'text' => __('Pay with crypto', 'orboni-for-learnpress')];
        }

        return $actions;
    }

    /**
     * A crypto order the student may not cancel: its page may still be paid,
     * money for it arrived or is on its way, or a coin was chosen on one of
     * its pages that is open or ran out less than an hour ago (a transfer
     * sent from an exchange may not be seen yet). Cancelled, it would be
     * paid and nobody enrolled, or the payment held for review.
     */
    private static function kept($order_id)
    {
        $order_id = (int) $order_id;

        return (string) Orboni_LP_Orders::meta($order_id, '_payment_method') === Orboni_LP_Settings::ID
            && (Orboni_LP_Orders::page_open($order_id) || Orboni_LP_Orders::waiting($order_id) || Orboni_LP_Orders::part_paid_closed($order_id)
                || Orboni_LP_Orders::coin_waits($order_id));
    }

    /**
     * No "Cancel" in the profile's orders for such an order.
     *
     * @param  string|false  $url
     * @param  int  $order_id
     * @return string|false
     */
    public static function cancel_url($url, $order_id)
    {
        return $url && self::kept($order_id) ? false : $url;
    }

    /**
     * A Cancel link opened anyway (a tab opened before the page, a link
     * kept): refused for such an order, as LearnPress refuses one it cannot
     * cancel, before LearnPress's own handler cancels it.
     *
     * The link is offered on what was last read back. While the order's
     * newest page ended less than a day ago, Orboni may have seen a transfer
     * since (the read-backs are hours apart by then), or still take a late
     * one: its pages are read back first, and a payment found keeps the
     * order, or completes it, when LearnPress's own handler then refuses the
     * Cancel. Pages that cannot be read just now keep it too.
     */
    public static function refuse_cancel()
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- LearnPress's own link: its nonce is checked here as LearnPress checks it.
        if (empty($_REQUEST['cancel-order']) || empty($_REQUEST['lp-nonce']) || is_admin()
            || ! wp_verify_nonce(sanitize_text_field(wp_unslash($_REQUEST['lp-nonce'])), 'cancel-order')) {
            return;
        }
        $order_id = absint(wp_unslash($_REQUEST['cancel-order']));
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        $order = Orboni_LP_Orders::get($order_id);
        if (! $order || ! in_array(get_current_user_id(), $order->get_users(), true) || Orboni_LP_Orders::status($order_id) !== 'pending'
            || (string) Orboni_LP_Orders::meta($order_id, '_payment_method') !== Orboni_LP_Settings::ID) {
            return;
        }
        if (! self::kept($order_id) && Orboni_LP_Orders::late($order_id) && Orboni_LP_Settings::secret_key() !== '') {
            if (! Orboni_LP_Orders::read_back($order_id)) {
                self::refuse(__('Your crypto payment could not be checked just now, so this order cannot be cancelled yet. Please try again in a few minutes.', 'orboni-for-learnpress'));
            }
            // Paid meanwhile, it is completed now: LearnPress's own handler refuses the Cancel.
            if (Orboni_LP_Orders::status($order_id) !== 'pending') {
                return;
            }
        }
        if (! self::kept($order_id)) {
            return;
        }
        if (! Orboni_LP_Orders::page_open($order_id) && ! Orboni_LP_Orders::waiting($order_id) && ! Orboni_LP_Orders::part_paid_closed($order_id)) {
            // Kept for the coin chosen on a page that ran out less than an hour ago.
            self::refuse(__('A coin was chosen on this order\'s crypto payment page, so the order cannot be cancelled until an hour after that page ran out: a payment sent from an exchange may still arrive. Please try again later.', 'orboni-for-learnpress'));
        }

        self::refuse(__('This order cannot be cancelled while its crypto payment page is open or a payment for it has arrived.', 'orboni-for-learnpress'));
    }

    /** Back to the profile's orders, saying why the order was not cancelled. */
    private static function refuse($why)
    {
        learn_press_set_message(['status' => 'error', 'content' => $why]);
        wp_safe_redirect(learn_press_user_profile_link(get_current_user_id(), LP_Settings::instance()->get('profile_endpoints.orders', 'orders')));
        exit;
    }

    /** On the method's settings: what keeps crypto from the checkout, and test mode. */
    public static function settings_notices()
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- which settings screen is open, read only.
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : '';
        $section = isset($_GET['section']) ? sanitize_key(wp_unslash($_GET['section'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        if ($page !== 'learn-press-settings' || $tab !== 'payments' || $section !== Orboni_LP_Settings::ID || ! current_user_can('manage_options')) {
            return;
        }

        $notices = [];
        $currency = Orboni_LP_Settings::currency();
        if (! Orboni_LP_Settings::supports_currency($currency)) {
            $notices[] = ['warning', sprintf(
                /* translators: 1: the site's currency code, e.g. NGN, 2: the codes Orboni takes, comma-separated */
                __('Orboni does not take prices in %1$s, this site\'s currency: crypto is not offered at checkout. It takes %2$s.', 'orboni-for-learnpress'),
                $currency,
                implode(', ', array_keys(Orboni_LP_Settings::CURRENCIES))
            )];
        }

        $key = Orboni_LP_Settings::saved_secret_key();
        if ($key === '') {
            $notices[] = ['warning', __('Crypto is offered at checkout once it is enabled and its secret key is saved here.', 'orboni-for-learnpress')];
        } elseif (Orboni_LP_Settings::secret_key() === '') {
            $notices[] = ['error', __('The secret key is not one: it starts with sk_live_ or sk_test_ (a publishable key, pk_…, will not work). Crypto is not offered at checkout until it is.', 'orboni-for-learnpress')];
        }
        $webhook = Orboni_LP_Settings::saved_webhook_secret();
        if ($webhook !== '' && Orboni_LP_Settings::webhook_secret() === '') {
            $notices[] = ['error', __('The webhook signing secret starts with whsec_: until it does, webhooks are refused, and orders are completed only when the student comes back or at the next scheduled check, which can be hours later.', 'orboni-for-learnpress')];
        }
        if (Orboni_LP_Settings::is_test_key()) {
            $notices[] = ['info', __('Crypto is in test mode: a test key makes test payments only. Open the payment page while signed in to your Orboni dashboard to simulate one.', 'orboni-for-learnpress')];
        }

        foreach ($notices as [$type, $text]) {
            echo '<div class="notice notice-'.esc_attr($type).'"><p>'.esc_html($text).'</p></div>';
        }
    }
}
