<?php

defined('ABSPATH') || exit;

/**
 * "Crypto" among LearnPress's payment methods. LearnPress's checkout makes
 * the order and hands it to `process_payment()`, which sends the student to
 * Orboni's payment page for it (a session made, or the open one reused).
 * The order then follows the payment ({@see Orboni_LP_Orders}): the webhook,
 * the student's return and scheduled checks read it back.
 *
 * One-time payments only: an order an add-on marks for a subscription plan
 * is refused at checkout, and the student picks another method.
 */
class Orboni_LP_Gateway extends LP_Gateway_Abstract
{
    /**
     * Time a payment page must still have to be reused when the student
     * opens it again: less, and they get a new one. A page Orboni still
     * calls open may be past its time (held open while a network cannot be
     * read).
     */
    public const REUSE_MIN_SECONDS = 300;

    /** LearnPress's order meta naming the plan of a subscription an add-on sells. */
    private const SUBSCRIPTION_PLAN = '_lp_subscription_plan_id';

    /** @var string */
    public $id = Orboni_LP_Settings::ID;

    public function __construct()
    {
        $this->method_title = __('Crypto (Orboni)', 'orboni-for-learnpress');
        $this->method_description = __('USDT, USDC, BTC, ETH and other coins, paid straight to your own wallets through Orboni. One-time payments.', 'orboni-for-learnpress');
        $this->title = Orboni_LP_Settings::title();
        $this->description = Orboni_LP_Settings::description();
        $this->icon = ORBONI_LP_URL.'assets/images/orboni.svg';

        parent::__construct();
    }

    /** Offered at checkout only once ticked, with a key, in a currency Orboni takes. */
    public function is_enabled()
    {
        return Orboni_LP_Settings::is_enabled() && Orboni_LP_Settings::is_configured();
    }

    /** The icon and the title: LearnPress's checkout shows the icon alone when there is one. */
    public function get_icon()
    {
        return '<img class="gateway-icon orboni-lp-icon" src="'.esc_url($this->icon).'" alt="" width="24" height="24" style="vertical-align:middle;width:24px;height:24px"> '.esc_html($this->get_title());
    }

    /** Under the method when it is chosen. */
    public function get_payment_form()
    {
        return '<p>'.esc_html($this->get_description()).'</p>';
    }

    /**
     * The method's fields under LearnPress → Settings → Payments → Crypto
     * (Orboni), saved by LearnPress into the option `learn_press_orboni`.
     *
     * @return array<int, array<string, mixed>>
     */
    public function get_settings()
    {
        return [
            [
                'type' => 'title',
                'desc' => esc_html__('Students pay with USDT, USDC, BTC, ETH or another coin on Orboni\'s payment page, straight to the wallets set in your Orboni dashboard.', 'orboni-for-learnpress'),
            ],
            [
                'title' => __('Enable', 'orboni-for-learnpress'),
                'id' => '[enable]',
                'default' => 'no',
                'type' => 'checkbox',
                'desc' => esc_html__('Offer crypto at checkout.', 'orboni-for-learnpress'),
            ],
            [
                'title' => __('Title', 'orboni-for-learnpress'),
                'id' => '[title]',
                'default' => __('Crypto', 'orboni-for-learnpress'),
                'type' => 'text',
            ],
            [
                'title' => __('Description', 'orboni-for-learnpress'),
                'id' => '[description]',
                'default' => __('Pay with USDT, USDC, BTC, ETH or another coin on the next page.', 'orboni-for-learnpress'),
                'type' => 'textarea',
            ],
            [
                'title' => __('Secret key', 'orboni-for-learnpress'),
                'id' => '[secret_key]',
                'default' => '',
                'type' => 'password',
                'desc' => esc_html__('In the Orboni dashboard, Developers → API keys: sk_live_… or sk_test_…. A test key makes test payments only.', 'orboni-for-learnpress'),
            ],
            [
                'title' => __('Webhook signing secret', 'orboni-for-learnpress'),
                'id' => '[webhook_secret]',
                'default' => '',
                'type' => 'password',
                'desc' => esc_html__('In the Orboni dashboard, Developers → Webhooks: add an endpoint at this address, then paste its signing secret (whsec_…) here:', 'orboni-for-learnpress')
                    .' <code>'.esc_html(Orboni_LP_Webhook::url()).'</code><br>'
                    .esc_html__('Orders are completed without it too, when the student comes back from the payment page or at the next scheduled check, which can be hours later; with it, at once.', 'orboni-for-learnpress'),
            ],
            [
                'title' => __('Debug log', 'orboni-for-learnpress'),
                'id' => '[debug]',
                'default' => 'no',
                'type' => 'checkbox',
                'desc' => esc_html__('Write requests and webhooks to the site\'s PHP error log. Errors are written either way; keys never.', 'orboni-for-learnpress'),
            ],
            ['type' => 'sectionend'],
        ];
    }

    /**
     * Place order pressed with Crypto: the order goes to Orboni's payment
     * page. A refusal is an exception, which LearnPress's checkout shows with
     * the cart kept; the order it made stays Pending, with a note saying why.
     *
     * @param  int  $order_id
     * @return array{result: string, redirect: string}
     *
     * @throws Exception what to tell the student
     */
    public function process_payment($order_id)
    {
        $order = Orboni_LP_Orders::get($order_id);
        if (! $order) {
            throw new Exception(esc_html(self::refusal('unavailable')));
        }

        $page = self::payment_page($order);
        if (is_wp_error($page)) {
            if ($page->get_error_code() === 'paid') {
                return ['result' => 'success', 'redirect' => $order->get_checkout_order_received_url()];
            }

            throw new Exception(esc_html($page->get_error_message()));
        }

        return ['result' => 'success', 'redirect' => $page];
    }

    /**
     * The order's payment page: the open one for its amount, or a new one.
     * The checkout and the order's "Pay" link both come here.
     *
     * @param  LP_Order  $order
     * @return string|WP_Error the page's address; or why not, as a code of {@see refusal()}: `paid` when the order is paid already
     */
    public static function payment_page($order)
    {
        $order_id = (int) $order->get_id();
        $total = (float) $order->get_total();

        // Only an order waiting for its payment is paid: LearnPress's REST checkout
        // (4.5) takes up a failed or cancelled one of the student's again, and its
        // classic checkout (4.4) the one it made in the same visit.
        if (! in_array(Orboni_LP_Orders::status($order_id), ['pending', 'processing'], true)) {
            return self::refused('closed');
        }

        // Nothing to pay: completed as LearnPress completes a free order.
        if ($total <= 0) {
            $order->payment_complete();

            return self::refused('paid');
        }

        if ((string) get_post_meta($order_id, self::SUBSCRIPTION_PLAN, true) !== '') {
            Orboni_LP_Orders::note($order, __('The order is for a subscription plan, which crypto cannot pay: crypto is sent from the student\'s wallet each time, and nothing is charged later by itself.', 'orboni-for-learnpress'));

            return self::refused('subscription');
        }

        $currency = strtoupper((string) $order->get_currency());
        if (! Orboni_LP_Settings::supports_currency($currency)) {
            return self::refused('currency', $currency);
        }
        if (Orboni_LP_Settings::secret_key() === '') {
            return self::refused('unavailable');
        }

        $amount = Orboni_LP_Settings::minor($total, $currency);
        if ($currency === 'USD' && $amount < Orboni_LP_Settings::MIN_CENTS) {
            return self::refused('minimum_usd');
        }

        $api = new Orboni_LP_Api(Orboni_LP_Settings::secret_key());

        // Opened again while a payment for the order is on its way, or paid meanwhile
        // on the page open before: the order follows that, never a second page.
        // A page that cannot be read now may be one of those: none is made then.
        $existing = (string) Orboni_LP_Orders::meta($order_id, Orboni_LP_Orders::META_SESSION);
        $session = $existing !== '' ? $api->get_session($existing) : null;
        if (is_wp_error($session) && ! self::not_found($session)) {
            Orboni_LP_Log::error(sprintf('Order %d: could not read session %s, so no new one is made: %s', $order_id, $existing, $session->get_error_message()));

            return self::refused('unavailable');
        }
        if (is_array($session) && self::part_paid_closed($session)) {
            // Part of it arrived before the page closed: the site settles that first.
            return self::refused('part_paid');
        }
        if (is_array($session) && self::money_moving($session)) {
            Orboni_LP_Orders::sync($order_id, $existing);
            $order = Orboni_LP_Orders::get($order_id);
            if ($order && Orboni_LP_Orders::status($order_id) === 'completed') {
                return self::refused('paid');
            }

            // Never "you will be enrolled" for a payment that asks less than the order comes to now.
            return self::refused($order && self::covers($order, $session) ? 'moving' : 'short');
        }

        return self::session_url($order, $api, $amount, $currency, $session);
    }

    /**
     * Money arrived, or is on its way, on this session: a payment the order
     * follows. Part of the amount on a page that closed is not one.
     *
     * @param  array<string, mixed>  $session
     */
    public static function money_moving(array $session)
    {
        $payment = (string) ($session['payment_status'] ?? '');

        return in_array($payment, ['paid', 'processing', 'held'], true)
            || ($payment === 'partially_paid' && ($session['status'] ?? '') !== 'expired');
    }

    /**
     * A page that asks what the order comes to now, in its currency: the
     * student is never sent to pay less than is due, nor told a payment
     * there enrols them (an order whose total was changed after the page
     * was made).
     *
     * @param  LP_Order  $order
     * @param  mixed  $session
     */
    public static function covers($order, $session)
    {
        $currency = strtoupper((string) $order->get_currency());

        return is_array($session) && strtoupper((string) ($session['currency'] ?? '')) === $currency
            && (int) ($session['amount_total'] ?? 0) >= Orboni_LP_Settings::minor((float) $order->get_total(), $currency);
    }

    /**
     * Whether every page with money on it that the order waits for
     * ({@see Orboni_LP_Orders::waiting_pages()}) asks what the order comes to
     * now, as kept when it was made (its amount and currency): the order's
     * page and the profile say a payment enrols the student only then. A
     * page with no amount kept (made before 1.0.4, the order's current one
     * aside) counts as covering.
     *
     * @param  LP_Order  $order
     */
    public static function waiting_covers($order)
    {
        $order_id = (int) $order->get_id();
        $priced = Orboni_LP_Orders::meta($order_id, Orboni_LP_Orders::META_PRICED);
        $priced = is_array($priced) ? $priced : [];
        $current = (string) Orboni_LP_Orders::meta($order_id, Orboni_LP_Orders::META_SESSION);
        $currency = strtoupper((string) $order->get_currency());
        $due = Orboni_LP_Settings::minor((float) $order->get_total(), $currency);
        foreach (Orboni_LP_Orders::waiting_pages($order_id) as $page) {
            $asked = (string) ($priced[$page] ?? ($page === $current ? Orboni_LP_Orders::meta($order_id, Orboni_LP_Orders::META_AMOUNT) : ''));
            if (preg_match('/^(\d+)([a-z]+)$/', $asked, $m) === 1 && (strtoupper($m[2]) !== $currency || (int) $m[1] < $due)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The page closed with part of the amount paid.
     *
     * @param  array<string, mixed>  $session
     */
    public static function part_paid_closed(array $session)
    {
        return ($session['status'] ?? '') === 'expired' && ($session['payment_status'] ?? '') === 'partially_paid';
    }

    /** Orboni has no such session (another key's mode, a site moved): nothing can be paid on it. */
    public static function not_found(WP_Error $error)
    {
        $data = $error->get_error_data();

        return $error->get_error_code() === 'orboni_bad_session_id' || (is_array($data) && (int) ($data['status'] ?? 0) === 404);
    }

    /**
     * The payment page for the order: the open session for its amount, or a
     * new one.
     *
     * @param  LP_Order  $order
     * @param  array<string, mixed>|WP_Error|null  $current  the order's current session, already read
     * @return string|WP_Error the page's address, or what to tell the student
     */
    private static function session_url($order, Orboni_LP_Api $api, $amount, $currency, $current)
    {
        $order_id = (int) $order->get_id();
        $priced = $amount.strtolower($currency);

        // Opened again for the same amount: the session still open is reused,
        // unless it has run out or is about to (REUSE_MIN_SECONDS). One with a coin
        // chosen on it, whatever time it has left: the student may be paying it.
        if ((self::reusable($current) || (Orboni_LP_Orders::picking($order, $current) && is_string($current['url'] ?? null)))
            && (string) Orboni_LP_Orders::meta($order_id, Orboni_LP_Orders::META_AMOUNT) === $priced) {
            Orboni_LP_Log::info(sprintf('Order %d: session %s reused.', $order_id, $current['id']));

            return $current['url'];
        }

        // The key is kept while a try fails, so a session Orboni made for a try
        // whose answer was lost is the one the next try gets.
        $attempt = (int) Orboni_LP_Orders::meta($order_id, Orboni_LP_Orders::META_ATTEMPT) + 1;
        $body = self::session_body($order, $amount, $currency);
        $session = $api->create_session($body, self::idempotency_key($order, $amount, $currency, $attempt));

        // That lost try was sent with other details (the student's language, a
        // changed title): Orboni refuses the key for them, and a new one is taken.
        if (is_wp_error($session) && self::error_type($session) === 'idempotency_error' && (int) (($session->get_error_data())['status'] ?? 0) === 400) {
            $attempt++;
            $session = $api->create_session($body, self::idempotency_key($order, $amount, $currency, $attempt));
        }

        if (is_wp_error($session)) {
            $type = self::error_type($session);
            Orboni_LP_Log::error(sprintf('Order %d: Orboni refused a session (%s): %s', $order_id, $type, $session->get_error_message()));
            Orboni_LP_Orders::note($order, sprintf(
                /* translators: %s: Orboni's error, e.g. "authentication_error: Invalid API key." */
                __('Orboni did not open a payment page: %s', 'orboni-for-learnpress'),
                $type.': '.$session->get_error_message()
            ));

            // Under the minimum of every network it could be paid on.
            if ($type === 'amount_too_small') {
                return self::refused('minimum');
            }
            // Outside Orboni's own limits, at either end.
            $param = is_array($session->get_error_data()) ? (string) (($session->get_error_data())['param'] ?? '') : '';
            if ($type === 'invalid_request_error' && $param === 'amount') {
                return self::refused('amount');
            }

            return self::refused('unavailable');
        }

        if (! is_string($session['id'] ?? null) || ! is_string($session['url'] ?? null)) {
            Orboni_LP_Log::error(sprintf('Order %d: Orboni answered without a session id or url.', $order_id));

            return self::refused('unavailable');
        }

        $known = Orboni_LP_Orders::sessions($order_id);
        $known[] = $session['id'];
        $expires = (int) ($session['expires_at'] ?? 0) ?: time() + HOUR_IN_SECONDS;

        // Saved before the student sees the page: a payment on a page the order
        // does not know would be nobody's. The same page comes back on the next try.
        Orboni_LP_Orders::set_meta($order_id, Orboni_LP_Orders::META_SESSIONS, array_values(array_unique($known)));
        wp_cache_delete($order_id, 'post_meta');
        if (! in_array($session['id'], Orboni_LP_Orders::sessions($order_id), true)) {
            Orboni_LP_Log::error(sprintf('Order %d: session %s was not saved with the order.', $order_id, $session['id']));

            return self::refused('unavailable');
        }
        Orboni_LP_Orders::set_meta($order_id, Orboni_LP_Orders::META_SESSION, $session['id']);
        Orboni_LP_Orders::set_meta($order_id, Orboni_LP_Orders::META_AMOUNT, $priced);
        $all = Orboni_LP_Orders::meta($order_id, Orboni_LP_Orders::META_PRICED);
        $all = is_array($all) ? $all : [];
        $all[$session['id']] = $priced;
        Orboni_LP_Orders::set_meta($order_id, Orboni_LP_Orders::META_PRICED, array_slice($all, -20, null, true));
        Orboni_LP_Orders::set_meta($order_id, Orboni_LP_Orders::META_ATTEMPT, $attempt);
        Orboni_LP_Orders::set_meta($order_id, Orboni_LP_Orders::META_EXPIRES, $expires);
        Orboni_LP_Orders::note($order, sprintf(
            /* translators: 1: Orboni checkout session id, 2: the amount, with its currency */
            __('Student sent to the Orboni payment page (session %1$s, %2$s).', 'orboni-for-learnpress'),
            $session['id'],
            Orboni_LP_Settings::format_minor($amount, $currency)
        ));
        Orboni_LP_Orders::schedule($order_id, $expires);

        Orboni_LP_Log::info(sprintf('Order %d: session %s for %s.', $order_id, $session['id'], Orboni_LP_Settings::format_minor($amount, $currency)));

        return $session['url'];
    }

    /**
     * A session the student can still pay on: open, with its page, and more
     * than REUSE_MIN_SECONDS before it runs out.
     *
     * @param  mixed  $session
     */
    public static function reusable($session)
    {
        return is_array($session)
            && ($session['status'] ?? '') === 'open'
            && is_string($session['url'] ?? null)
            && (int) ($session['expires_at'] ?? 0) > time() + self::REUSE_MIN_SECONDS;
    }

    /** To Orboni's payment page (its host allowed for this one redirect). */
    public static function redirect_to($url)
    {
        $host = (string) wp_parse_url($url, PHP_URL_HOST);
        add_filter('allowed_redirect_hosts', static function ($hosts) use ($host) {
            $hosts[] = $host;

            return $hosts;
        });

        wp_safe_redirect($url, 303);
        exit;
    }

    /**
     * @param  LP_Order  $order
     * @return array<string, mixed>
     */
    private static function session_body($order, $amount, $currency)
    {
        $order_id = (int) $order->get_id();
        $users = $order->get_users();
        $user = get_userdata((int) ($users[0] ?? 0));
        $email = $user ? (string) $user->user_email : (string) $order->get_checkout_email();
        $locale = $user ? get_user_locale($user) : determine_locale();

        $body = [
            'amount' => $amount,
            'currency' => strtolower($currency),
            'description' => self::fit(self::items($order), 250),
            'details' => self::fit(sprintf(
                /* translators: 1: order number, e.g. #0000000123, 2: site name */
                __('Order %1$s at %2$s', 'orboni-for-learnpress'),
                $order->get_order_number(),
                wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES)
            ), 500),
            'client_reference_id' => (string) $order_id,
            'customer_email' => is_email($email) ? $email : null,
            'locale' => str_replace('_', '-', (string) $locale),
            // Orboni puts the page's own id in place of the placeholder: the student comes back to the page they left.
            'success_url' => Orboni_LP_Plugin::return_url($order_id, 'return', Orboni_LP_Plugin::SESSION_PLACEHOLDER),
            'cancel_url' => Orboni_LP_Plugin::return_url($order_id, 'cancel', Orboni_LP_Plugin::SESSION_PLACEHOLDER),
            'metadata' => [
                'learnpress_order_id' => (string) $order_id,
                'learnpress_site' => Orboni_LP_Settings::site_key(),
            ],
        ];

        return array_filter($body, static function ($value) {
            return $value !== null && $value !== '';
        });
    }

    /**
     * "Watercolour basics", or "Watercolour basics, Oil painting": the
     * order's courses, what the payment page shows as the purchase.
     *
     * @param  LP_Order  $order
     */
    private static function items($order)
    {
        $names = [];
        foreach ((array) $order->get_all_items() as $item) {
            $name = trim(wp_strip_all_tags(html_entity_decode((string) ($item['order_item_name'] ?? ''), ENT_QUOTES, 'UTF-8')), " \t\n\r\0\x0B");
            if ($name === '' && ! empty($item['item_id'])) {
                $name = trim(wp_strip_all_tags(get_the_title((int) $item['item_id'])), " \t\n\r\0\x0B");
            }
            if ($name !== '') {
                $names[] = $name;
            }
        }

        if ($names === []) {
            return sprintf(
                /* translators: %s: order number, e.g. #0000000123 */
                __('Order %s', 'orboni-for-learnpress'),
                $order->get_order_number()
            );
        }

        return implode(', ', array_unique($names));
    }

    /**
     * At most `$max` characters, cut at a word with an ellipsis. Only the
     * multibyte functions WordPress provides without mbstring
     * (`mb_strlen()`, `mb_substr()`); the space looked for is one byte.
     */
    private static function fit($text, $max)
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) $text), " \t\n\r\0\x0B");
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        $cut = mb_substr($text, 0, $max - 1);
        $space = strrpos($cut, ' ');
        if ($space !== false && mb_strlen(substr($cut, 0, $space)) > $max / 2) {
            $cut = substr($cut, 0, $space);
        }

        return rtrim($cut, ' ,.;:').'…';
    }

    /**
     * The site, the order, the amount and the try. The order's own random
     * key is in it too: a site restored from a backup numbers its orders
     * again, and Orboni keeps a key a day.
     *
     * @param  LP_Order  $order
     */
    private static function idempotency_key($order, $amount, $currency, $attempt)
    {
        $instance = substr(hash('sha256', (string) $order->get_order_key()), 0, 8);

        return sprintf('lp-%s-%d-%s-%d%s-%d', Orboni_LP_Settings::site_key(), (int) $order->get_id(), $instance, $amount, strtolower($currency), $attempt);
    }

    private static function error_type(WP_Error $error)
    {
        $data = $error->get_error_data();

        return is_array($data) ? (string) ($data['type'] ?? '') : '';
    }

    private static function refused($code, $currency = '')
    {
        return new WP_Error($code, self::refusal($code, $currency));
    }

    /**
     * What the student is told when crypto cannot take the order: at
     * checkout, and on the order's page after its "Pay with crypto" link.
     *
     * @param  string  $currency  the order's, for `currency`
     */
    public static function refusal($code, $currency = '')
    {
        switch ($code) {
            case 'paid':
                return __('This order is paid.', 'orboni-for-learnpress');

            case 'moving':
                return Orboni_LP_Plugin::on_its_way();

            case 'short':
                return __('A payment for this order has arrived or is on its way, but it does not cover what the order comes to now. Please contact us about the difference: what you sent is not lost.', 'orboni-for-learnpress');

            case 'part_paid':
                return __('Part of your payment arrived before the payment page closed. Please contact us about this order before paying again: what you sent is not lost.', 'orboni-for-learnpress');

            case 'closed':
                return __('This order is no longer waiting for a payment, so it cannot be paid with crypto.', 'orboni-for-learnpress');

            case 'subscription':
                return __('A subscription cannot be paid with crypto. Please choose another payment method.', 'orboni-for-learnpress');

            case 'currency':
                return sprintf(
                    /* translators: %s: the order's currency code, e.g. NGN */
                    __('Crypto payments are not taken in %s.', 'orboni-for-learnpress'),
                    strtoupper((string) $currency)
                );

            case 'minimum_usd':
                return __('This order is below the minimum for a crypto payment ($1).', 'orboni-for-learnpress');

            case 'minimum':
                return __('This order is below the minimum amount for a crypto payment.', 'orboni-for-learnpress');

            case 'amount':
                return __('This amount is too small or too large for a crypto payment.', 'orboni-for-learnpress');
        }

        return __('Crypto payment is not available right now. Please try again in a minute or choose another payment method.', 'orboni-for-learnpress');
    }
}
