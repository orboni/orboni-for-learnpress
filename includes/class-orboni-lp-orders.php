<?php

defined('ABSPATH') || exit;

/**
 * An Orboni checkout session, read back, onto its LearnPress order. The one
 * place an order changes for a payment: the webhook, the student's return,
 * the page's back link and the scheduled check all come here with the
 * session as Orboni shows it now, so the order follows the payment whatever
 * arrives first, twice or out of order.
 *
 * - complete + paid → the order Completed, as LearnPress's own payment
 *   methods complete one: LearnPress enrols the student and sends its emails;
 * - on its way (processing), short of the amount (partially_paid) or held
 *   for the merchant's review (held) → the order stays Pending, with a note;
 * - expired with nothing paid → a note; the order stays Pending, and the
 *   student pays it again from its "Pay with crypto" link;
 * - money that paid it left the chain → the order Failed, on which
 *   LearnPress ends the enrolment it gave: the webhook says it
 *   (`payment_reversed`), and so does the session (`review_reason`), in case
 *   that was lost. Paid in full again → the order Completed again, and
 *   LearnPress gives the enrolment back. Nothing else takes a paid order back;
 * - cancelled, by the student, an admin or another plugin → its pages that
 *   can still be paid, late payments included, are closed at Orboni; never
 *   one money is on its way to, which a note names instead;
 * - completed (by one of its pages, or by hand) → its other pages that
 *   nobody may be paying are closed at Orboni once the request ends
 *   ({@see close_later()}); money held or part paid on one of them is
 *   noted, with one email ({@see money_elsewhere()});
 * - money on its way, held or part paid that Orboni then shows gone → the
 *   order still waits, as it did; a note and one email say so;
 * - a completed order this plugin paid, set back by a stale order screen or
 *   another change → a note and one email ({@see set_back()}).
 *
 * LearnPress completes an order and enrols its student in steps, the
 * enrolment only on a change of the order's status, and any of them can
 * fail. {@see META_STEP} keeps how far the order got and which page paid
 * it, so a later call does what is left and reads it back, and an order that
 * got there is left to the site's admins.
 *
 * The notes are the order's, for the site's admins; the student hears only
 * LearnPress's own emails.
 */
class Orboni_LP_Orders
{
    /** The session the order is paid on now. */
    public const META_SESSION = '_orboni_session_id';

    /** Every session made for the order: a student may still pay an older one. */
    public const META_SESSIONS = '_orboni_session_ids';

    /** The amount the current session asks, in the currency's smallest unit, and its currency. */
    public const META_AMOUNT = '_orboni_amount';

    public const META_ATTEMPT = '_orboni_attempt';

    public const META_EXPIRES = '_orboni_expires_at';

    /** What was last applied, by page: "status:payment_status". The same state twice adds no second note. */
    public const META_STATE = '_orboni_state';

    /**
     * How far its payment got, and the page that paid it, in one value:
     * "paying cs_…", "paid cs_…", "reversing cs_…" or "reversed cs_…".
     * LearnPress keeps no payment record of its own to read this from.
     */
    public const META_STEP = '_orboni_step';

    /** The webhook events already taken, so a retry or a replay adds nothing twice. */
    public const META_EVENTS = '_orboni_events';

    /** The random key the return, back and pay addresses carry. */
    public const META_TOKEN = '_orboni_token';

    /** What the site's admin was emailed about, by reason: each reason once. */
    public const META_ALERTED = '_orboni_alerted';

    /** The pages the back link left open for the coin chosen on them, said once each. */
    public const META_SPARED = '_orboni_spared';

    /** The order's pages a coin was chosen on, as read back, with their end: the student's Cancel waits for them ({@see coin_waits()}). */
    public const META_COINS = '_orboni_coins';

    /** What each page asked when it was made, by page ("2400usd"): whether the payment on it covers the order now. */
    public const META_PRICED = '_orboni_priced';

    /** Seconds after its end that a page with a coin chosen keeps the student's Cancel away: a transfer sent from an exchange may take that long to be seen. */
    private const COIN_SECONDS = 3600;

    /** Closes a request could not do for want of the order's lock: a row each, closed by the next read-back. */
    public const META_CLOSE = '_orboni_close';

    /** The pages a webhook's request kept to close, closed apart from it (WP-Cron): its answer never waits on Orboni. */
    public const CLOSE_HOOK = 'orboni_learnpress_close_kept';

    /** Seconds after a webhook's request that its queued close runs: once that request has let the order's lock go. */
    private const CLOSE_DELAY = 60;

    public const EVENTS_KEPT = 30;

    public const REVERSED = 'checkout.session.payment_reversed';

    public const EXTRA = 'checkout.session.extra_received';

    private const PAYING = 'paying';

    private const PAID = 'paid';

    private const REVERSING = 'reversing';

    private const REVERSED_STEP = 'reversed';

    /** The scheduled read-back (WP-Cron). */
    public const CHECK_HOOK = 'orboni_learnpress_check_order';

    /**
     * Minutes after the session is made, then after it expires, that it is
     * read back. Orboni completes a payment that arrives up to a day after
     * its page expired (`late_watch_hours`, 24).
     */
    private const CHECK_AFTER_CREATED = [10];

    private const CHECK_AFTER_EXPIRY = [2, 30, 65, 180, 480, 1440, 1500];

    /** Hours after a page expired that Orboni may still take a payment on it. */
    private const LATE_HOURS = 25;

    /** Minutes after it is paid or taken back: its money may leave the chain, or come back. */
    private const CHECK_AFTER_PAID = [60, 360, 720, 1440, 2160, 2880];

    /** Minutes, at least, to the next read-back when one could not be done, and the days after the page's end they go on for. */
    private const CHECK_AGAIN = 15;

    private const CHECK_AGAIN_DAYS = 3;

    /**
     * A payment on its way or held for review is read back, further apart
     * the longer ago its page ended (at most this many minutes), for as long
     * as Orboni watches a transfer on its way (`pending_watch_days`).
     */
    private const WATCH_LONGEST = 720;

    private const WATCH_DAYS = 14;

    /** The order's newest pages read by a check: a student may have paid an older one. */
    private const PAGES_READ = 10;

    /** Orboni's network keys as people write them; a network added later reads as its key. */
    private const CHAIN_NAMES = [
        'tron' => 'TRON', 'ethereum' => 'Ethereum', 'bsc' => 'BNB Chain', 'solana' => 'Solana', 'ton' => 'TON',
        'polygon' => 'Polygon', 'base' => 'Base', 'arbitrum' => 'Arbitrum', 'optimism' => 'Optimism',
        'avalanche' => 'Avalanche', 'bitcoin' => 'Bitcoin', 'litecoin' => 'Litecoin', 'dogecoin' => 'Dogecoin',
        'bitcoincash' => 'Bitcoin Cash', 'xrp' => 'XRP Ledger', 'stellar' => 'Stellar',
    ];

    /**
     * Orders whose enrolments LearnPress's own step went over in this
     * request. Its step reads a student's enrolment through a cache kept for
     * the request, so going over it twice in one would add a second one.
     *
     * @var array<int, true>
     */
    private static $stepped = [];

    /**
     * The courses of an order LearnPress meant to enrol its student in, in
     * this request: what its step was about to save.
     *
     * @var array<int, array<int, bool>>
     */
    private static $wanted = [];

    /** @var array<int, true> the completed orders whose other pages are closed once the request ends */
    private static $later = [];

    /** @var array<int, true> the completed orders whose other pages were kept in this request, to be closed apart from it */
    private static $queued = [];

    /** @var bool whether this request is a webhook's, which Orboni waits for: nothing here asks Orboni anything more */
    private static $answering = false;

    /** @var bool */
    private static $hooked = false;

    /** @var array<string, true> the changes of a paid order said in this request: told by two hooks, said once */
    private static $set_back = [];

    public static function register()
    {
        add_action(self::CHECK_HOOK, [self::class, 'check']);
        add_action(self::CLOSE_HOOK, [self::class, 'close_queued']);
        // Before LearnPress's own step, which runs at 10.
        add_action('learn-press/order/status-changed', [self::class, 'stepped'], 1);
        // Completed, however: its other pages are closed once the request ends. Set back from it: said.
        add_action('learn-press/order/status-changed', [self::class, 'status_changed'], 20, 3);
        // A status written to the post past LearnPress (another plugin's own update), which LearnPress does not tell.
        add_action('transition_post_status', [self::class, 'post_status'], 10, 3);
        // Last: the enrolment as it will be saved.
        add_filter('learn-press/order/user-course-data', [self::class, 'wants'], PHP_INT_MAX, 2);
        add_filter('learn-press/order/completed/update-user-item/another-case/bool', [self::class, 'handled_elsewhere'], PHP_INT_MAX, 3);
        // However it was cancelled: by the student, an admin or another plugin.
        add_action('learn-press/order/status-cancelled', [self::class, 'cancelled']);
    }

    /** @param  int  $order_id */
    public static function stepped($order_id)
    {
        self::$stepped[(int) $order_id] = true;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  LP_Order  $order
     * @return array<string, mixed>
     */
    public static function wants($data, $order)
    {
        if (is_array($data) && $order instanceof LP_Order) {
            self::$wanted[(int) $order->get_id()][(int) ($data['item_id'] ?? 0)] = true;
        }

        return $data;
    }

    /**
     * An add-on saving the enrolment its own way: nothing to read back here.
     *
     * @param  bool  $other
     * @param  array<string, mixed>  $data
     * @param  LP_Order  $order
     */
    public static function handled_elsewhere($other, $data, $order)
    {
        if ($other && is_array($data) && $order instanceof LP_Order) {
            self::$wanted[(int) $order->get_id()][(int) ($data['item_id'] ?? 0)] = false;
        }

        return $other;
    }

    /** The order, fresh from the database, or null. @return LP_Order|null */
    public static function get($order_id)
    {
        $order_id = (int) $order_id;
        if ($order_id <= 0 || get_post_type($order_id) !== LP_ORDER_CPT) {
            return null;
        }
        clean_post_cache($order_id);

        return new LP_Order($order_id);
    }

    /** The order's status as saved, without LearnPress's `lp-`: pending, completed, failed… */
    public static function status($order_id)
    {
        clean_post_cache((int) $order_id);

        return preg_replace('/^lp-/', '', (string) get_post_status((int) $order_id));
    }

    /** @return mixed the meta's value, or '' */
    public static function meta($order_id, $key)
    {
        return get_post_meta((int) $order_id, $key, true);
    }

    public static function set_meta($order_id, $key, $value)
    {
        update_post_meta((int) $order_id, $key, $value);
    }

    /** @return list<string> */
    public static function sessions($order_id)
    {
        $known = self::meta($order_id, self::META_SESSIONS);

        return is_array($known) ? array_values(array_filter($known, 'is_string')) : [];
    }

    /** The order's random key for its return, back and pay addresses, made the first time it is asked. */
    public static function token($order_id)
    {
        $token = (string) self::meta($order_id, self::META_TOKEN);
        if ($token === '') {
            $token = bin2hex(random_bytes(16));
            self::set_meta($order_id, self::META_TOKEN, $token);
        }

        return $token;
    }

    /** A note on the order, which LearnPress shows its admins. @param  LP_Order|int  $order */
    public static function note($order, $message)
    {
        $order = $order instanceof LP_Order ? $order : self::get($order);
        if ($order) {
            $order->add_note($message);
        }
    }

    /**
     * One of the order's sessions read back and applied, with the order to
     * itself: the webhook, the student's return and a check can land in the
     * same second, and a session read before the lock could be older than
     * what another request has applied. A step that fails is logged, and a
     * later call goes on from it; the event is taken only after them all.
     *
     * @return array{0: string, 1: array<string, mixed>|null} `applied`,
     *                                                        `duplicate` (an event already taken), `none` (no such order) or
     *                                                        `gone` (Orboni has no such session); or, to be tried again, `busy`,
     *                                                        `unavailable` (Orboni did not answer) or `failed`. Then the session,
     *                                                        when it was read.
     */
    public static function sync($order_id, $session_id, $event = '', $event_id = '')
    {
        $order_id = (int) $order_id;
        $lock = 'orboni_learnpress_lock_'.$order_id;
        if (! Orboni_LP_Lock::take($lock)) {
            self::check_again($order_id);

            return ['busy', null];
        }

        $session = null;
        try {
            $order = self::get($order_id);
            if (! $order) {
                return ['none', null];
            }

            $taken = self::meta($order_id, self::META_EVENTS);
            $taken = is_array($taken) ? $taken : [];
            if ($event_id !== '' && in_array($event_id, $taken, true)) {
                return ['duplicate', null];
            }

            $read = (new Orboni_LP_Api(Orboni_LP_Settings::secret_key()))->get_session($session_id);
            if (is_wp_error($read) && Orboni_LP_Gateway::not_found($read)) {
                // Another key's mode, a site moved: nothing can be paid on it, and nothing reads it again for that.
                Orboni_LP_Log::info(sprintf('Order %d: Orboni has no session %s.', $order_id, $session_id));

                return ['gone', null];
            }
            if (is_wp_error($read)) {
                Orboni_LP_Log::error(sprintf('Order %d: could not read session %s: %s', $order_id, $session_id, $read->get_error_message()));
                self::check_again($order_id);

                return ['unavailable', null];
            }
            $session = $read;

            self::apply($order, $session, $event);
            self::keep_watching($order_id, $session);

            if ($event_id !== '') {
                $taken[] = $event_id;
                self::set_meta($order_id, self::META_EVENTS, array_slice($taken, -self::EVENTS_KEPT));
            }

            return ['applied', $session];
        } catch (Throwable $e) {
            Orboni_LP_Log::error(sprintf('Order %d, session %s: %s Tried again later.', $order_id, $session_id, $e->getMessage()));
            self::check_again($order_id);

            return ['failed', $session];
        } finally {
            Orboni_LP_Lock::release($lock);
        }
    }

    /**
     * Read-backs for a new session: the order is right even when no webhook
     * is set up and the student never comes back, and a payment that arrives
     * up to a day after the page expired is still found.
     */
    public static function schedule($order_id, $expires_at)
    {
        $times = [];
        foreach (self::CHECK_AFTER_CREATED as $minutes) {
            $times[] = time() + $minutes * MINUTE_IN_SECONDS;
        }
        foreach (self::CHECK_AFTER_EXPIRY as $minutes) {
            $times[] = (int) $expires_at + $minutes * MINUTE_IN_SECONDS;
        }
        self::schedule_at((int) $order_id, $times);
    }

    /** @param  list<int>  $times */
    private static function schedule_at($order_id, array $times)
    {
        wp_clear_scheduled_hook(self::CHECK_HOOK, [$order_id]);
        foreach (array_unique($times) as $time) {
            wp_schedule_single_event($time, self::CHECK_HOOK, [$order_id]);
        }
    }

    /** A read-back at `$at`, unless one comes sooner. */
    private static function add_check($order_id, $at)
    {
        $next = wp_next_scheduled(self::CHECK_HOOK, [(int) $order_id]);
        if ($next === false || $next > $at) {
            wp_schedule_single_event($at, self::CHECK_HOOK, [(int) $order_id]);
        }
    }

    /** Seconds to the next read-back: a quarter of the time since the page ended, from 15 minutes. */
    private static function back_off($since, $longest)
    {
        return (int) min(max(self::CHECK_AGAIN * MINUTE_IN_SECONDS, $since / 4), $longest);
    }

    /**
     * Another read-back soon, after one that could not be done; further
     * apart the longer ago the order's newest page ended, for three days.
     * While money is on its way as last read back ({@see watched()}), for
     * as long as {@see keep_watching()} would read it: one read that fails
     * on day four must not end the watch, which only a read that worked
     * goes on with.
     */
    private static function check_again($order_id)
    {
        $past = time() - (int) self::meta($order_id, self::META_EXPIRES);
        if ($past < self::WATCH_DAYS * DAY_IN_SECONDS && self::watched($order_id)) {
            self::add_check($order_id, time() + self::back_off($past, self::WATCH_LONGEST * MINUTE_IN_SECONDS));
        } elseif ($past < self::CHECK_AGAIN_DAYS * DAY_IN_SECONDS) {
            self::add_check($order_id, time() + self::back_off($past, DAY_IN_SECONDS));
        }
    }

    /** One of the order's pages, as last read back, has money on its way, held, or part paid while open, and the order still waits. */
    private static function watched($order_id)
    {
        if (! in_array(self::status($order_id), ['pending', 'processing'], true)) {
            return false;
        }
        foreach (self::states($order_id) as $state) {
            [$status, $payment] = array_pad(explode(':', $state, 2), 2, '');
            if (in_array($payment, ['processing', 'held'], true) || ($payment === 'partially_paid' && $status === 'open')) {
                return true;
            }
        }

        return false;
    }

    /**
     * A payment on its way, held for review, or part paid on a page still
     * open, for an order still waiting: read back again, further apart the
     * longer ago its page ended, for 14 days, so it is recorded once final
     * (or accepted in the Orboni dashboard) even when no webhook comes.
     *
     * @param  array<string, mixed>  $session
     */
    private static function keep_watching($order_id, array $session)
    {
        $payment = (string) ($session['payment_status'] ?? '');
        $on_its_way = in_array($payment, ['processing', 'held'], true) || ($payment === 'partially_paid' && ($session['status'] ?? '') === 'open');
        $order = $on_its_way ? self::get($order_id) : null;
        if (! $order || ! self::belongs($order, $session) || ! in_array(self::status($order_id), ['pending', 'processing'], true)) {
            return;
        }

        $since = time() - (int) ($session['expires_at'] ?? 0);
        if ($since < self::WATCH_DAYS * DAY_IN_SECONDS) {
            self::add_check($order_id, time() + self::back_off($since, self::WATCH_LONGEST * MINUTE_IN_SECONDS));
        }
    }

    /** A scheduled read-back: the order's newest pages, the oldest of them first; then the pages a busy request kept to close. */
    public static function check($order_id)
    {
        $order_id = (int) $order_id;
        if (! self::get($order_id) || Orboni_LP_Settings::secret_key() === '') {
            return;
        }

        self::read_back($order_id);
        self::close_kept($order_id);
    }

    /**
     * The order's status changed, as LearnPress tells it.
     *
     * @param  int  $order_id
     * @param  string  $old
     * @param  string  $new
     */
    public static function status_changed($order_id, $old, $new)
    {
        if ((string) $new === 'completed' && (string) $old !== 'completed') {
            self::close_later((int) $order_id);
        }
        self::set_back((int) $order_id, (string) $old, (string) $new);
    }

    /**
     * An order's post status changed, by LearnPress or past it (another
     * plugin writing the post's status itself, which LearnPress does not
     * tell of). LearnPress's own changes are told twice, and said once.
     *
     * @param  string  $new
     * @param  string  $old
     * @param  WP_Post  $post
     */
    public static function post_status($new, $old, $post)
    {
        if (! $post instanceof WP_Post || $post->post_type !== LP_ORDER_CPT || $new === $old) {
            return;
        }
        $new = preg_replace('/^lp-/', '', (string) $new);
        $old = preg_replace('/^lp-/', '', (string) $old);
        if ($new === 'completed') {
            self::close_later((int) $post->ID);
        }
        self::set_back((int) $post->ID, $old, $new);
    }

    /**
     * A completed order this plugin paid, moved by someone else to a status
     * that waits for a payment, cancelled or failed: an order screen opened
     * before the payment and saved after it sets back the status it showed,
     * and only that save is said to be one; another change (another plugin,
     * an update on purpose) is said to be one. Nothing is changed back: a
     * note says so, and the site's admin gets one email. Not Refunded or the
     * trash, which nobody sets by mistake, and not this plugin's own change
     * after money left the chain, made while its step says so.
     */
    private static function set_back($order_id, $old, $new)
    {
        if ($old !== 'completed' || ! in_array($new, ['pending', 'processing', 'cancelled', 'failed'], true) || isset(self::$set_back[$order_id.':'.$new])) {
            return;
        }
        try {
            wp_cache_delete($order_id, 'post_meta');
            [$step, $paid_by] = self::step($order_id);
            if ($step !== self::PAID || $paid_by === '') {
                return;
            }
            self::$set_back[$order_id.':'.$new] = true;
            // LearnPress's order screen, saved. It posts the status it was opened with (WordPress's own field): another
            // one than the order had means it was opened before the payment, and sets back what it showed.
            $screen = is_admin() && (doing_action('save_post') || did_action('load-post.php'));
            $shown = $screen ? self::shown_status() : '';
            if ($screen && $shown !== '' && $shown !== $old) {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the order's new status, e.g. "Pending", 3: the status its screen showed, e.g. "Pending" */
                    __('This order was paid with crypto (Orboni payment page %1$s), and its status has just been changed to %2$s by its screen, which was opened while the order was %3$s, before the payment, and saved after it. If that was not meant, set it back to Completed.', 'orboni-for-learnpress'),
                    $paid_by,
                    LP_Order::get_status_label($new),
                    LP_Order::get_status_label($shown)
                );
            } elseif ($screen) {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the order's new status, e.g. "Pending" */
                    __('This order was paid with crypto (Orboni payment page %1$s), and its status has just been changed to %2$s on its screen.', 'orboni-for-learnpress'),
                    $paid_by,
                    LP_Order::get_status_label($new)
                );
            } else {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the order's new status, e.g. "Pending" */
                    __('This order was paid with crypto (Orboni payment page %1$s), and its status has just been changed to %2$s by another change than its screen (another plugin, or a change made on purpose). Check that it should not be Completed.', 'orboni-for-learnpress'),
                    $paid_by,
                    LP_Order::get_status_label($new)
                );
            }
            self::note($order_id, $text);
            self::alert($order_id, 'set_back:'.$paid_by.':'.$new, $text);
        } catch (Throwable $e) {
            // A listener of LearnPress's and WordPress's: the change itself goes on.
            Orboni_LP_Log::error(sprintf('Order %d: set to %s after it was paid, but that could not be noted: %s', $order_id, $new, $e->getMessage()));
        }
    }

    /** The status the order's screen was opened with, as WordPress's own field posts it, without `lp-`; an empty string when it posts none. */
    private static function shown_status()
    {
        $shown = '';
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read inside the order screen's own save, which checked its nonce first.
        if (isset($_POST['original_post_status']) && is_string($_POST['original_post_status'])) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the same.
            $shown = sanitize_key(wp_unslash($_POST['original_post_status']));
        }

        return (string) preg_replace('/^lp-/', '', $shown);
    }

    /**
     * An email to the site's admin address, once an order and reason: what
     * needs their attention, and the order's screen.
     *
     * @return bool whether it was sent now
     */
    private static function alert($order_id, $reason, $text)
    {
        $order_id = (int) $order_id;
        wp_cache_delete($order_id, 'post_meta');
        $alerted = self::meta($order_id, self::META_ALERTED);
        $alerted = is_array($alerted) ? array_values(array_filter($alerted, 'is_string')) : [];
        if (in_array($reason, $alerted, true)) {
            return false;
        }
        $alerted[] = $reason;
        self::set_meta($order_id, self::META_ALERTED, $alerted);

        $order = self::get($order_id);
        try {
            $sent = wp_mail((string) get_option('admin_email'), sprintf(
                /* translators: 1: site name, 2: order number, e.g. #0000000123 */
                __('[%1$s] A crypto payment needs your attention: order %2$s', 'orboni-for-learnpress'),
                wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES),
                $order ? $order->get_order_number() : (string) $order_id
            ), $text."\n\n".sprintf(
                /* translators: %s: the order's screen in the admin */
                __('The order: %s', 'orboni-for-learnpress'),
                admin_url('post.php?post='.$order_id.'&action=edit')
            )."\n");
        } catch (Throwable $e) {
            // Another plugin's mailer: the note says it all the same.
            Orboni_LP_Log::error(sprintf('Order %d: the email to the site\'s admin failed: %s', $order_id, $e->getMessage()));

            return false;
        }
        if (! $sent) {
            // The site's mailer refused it: logged, and not tried again (the note says it all the same).
            Orboni_LP_Log::error(sprintf('Order %d: the email to the site\'s admin could not be sent (%s).', $order_id, $reason));

            return false;
        }
        Orboni_LP_Log::info(sprintf('Order %d: the site\'s admin was emailed (%s).', $order_id, $reason));

        return true;
    }

    /**
     * The order's pages that nobody may be paying ({@see untouched()}),
     * closed at Orboni apart from the request that completed it, under the
     * order's lock: all but the page that paid it. Never a page with money
     * on its way, a coin chosen on it, or past its time: a second payment on
     * one of those is said ("paid as well"), with an email.
     *
     * A webhook's request asks Orboni nothing more (Orboni waits five
     * seconds for its answer, and counts the ones it does not get): the
     * pages are kept as a row ({@see META_CLOSE}) and closed by a WP-Cron
     * event of their own ({@see CLOSE_HOOK}). Any other request closes them
     * once what it printed is sent ({@see close_at_end()}).
     */
    public static function close_later($order_id)
    {
        $order_id = (int) $order_id;
        // Not while no key is saved, nor for an order with no page of Orboni's.
        if ($order_id <= 0 || Orboni_LP_Settings::secret_key() === '' || self::sessions($order_id) === [] || isset(self::$later[$order_id]) || isset(self::$queued[$order_id])) {
            return;
        }
        if (self::$answering) {
            self::$queued[$order_id] = true;
            if (self::keep_close($order_id)) {
                self::queue_close($order_id);
            }

            return;
        }
        if (! self::$hooked) {
            self::$hooked = true;
            // After WordPress has sent what the request printed (at 1).
            add_action('shutdown', [self::class, 'close_at_end'], 1000);
        }
        self::$later[$order_id] = true;
    }

    /**
     * The answer sent and the connection let go before anything is asked of
     * Orboni, where PHP's server can (WooCommerce's way, in its
     * `close_http_connection()`): the session written, the request kept
     * running after the browser leaves, then the server told the answer is
     * complete, or what is printed pushed out.
     */
    private static function let_go()
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        ignore_user_abort(true);
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        } else {
            flush();
        }
    }

    /** This request is a webhook's: what it would close is kept and closed apart from it ({@see close_later()}). */
    public static function answering()
    {
        self::$answering = true;
    }

    /**
     * The request ends, its answer sent (where PHP's server lets the
     * connection go before the script ends): the completed orders' other
     * pages, each order under its lock. When another request holds one, a
     * row of its own is kept ({@see META_CLOSE}), and the next read-back
     * closes them.
     */
    public static function close_at_end()
    {
        $todo = array_keys(self::$later);
        self::$later = [];
        if ($todo === []) {
            return;
        }
        self::let_go();
        foreach ($todo as $order_id) {
            $lock = 'orboni_learnpress_lock_'.$order_id;
            if (! Orboni_LP_Lock::take($lock)) {
                if (self::keep_close($order_id)) {
                    self::add_check($order_id, time() + self::CHECK_AGAIN * MINUTE_IN_SECONDS);
                    Orboni_LP_Log::info(sprintf('Order %d: busy, so its other pages are closed by the next check.', $order_id));
                }

                continue;
            }
            try {
                self::close_what($order_id);
            } catch (Throwable $e) {
                Orboni_LP_Log::error(sprintf('Order %d: its other pages were not closed: %s', $order_id, $e->getMessage()));
            } finally {
                Orboni_LP_Lock::release($lock);
            }
        }
    }

    /**
     * A row of its own on the order, so a read-back or the event closes its
     * pages: a token in each, so rows are deleted by their value, one at a
     * time.
     *
     * @return bool whether it was kept
     */
    private static function keep_close($order_id)
    {
        if (! add_post_meta($order_id, self::META_CLOSE, wp_slash((string) wp_json_encode(['token' => wp_generate_password(12, false), 'at' => time()])))) {
            Orboni_LP_Log::error(sprintf('Order %d: its other pages to close could not be kept, so they are left open until they run out.', $order_id));

            return false;
        }

        return true;
    }

    /**
     * The WP-Cron event that closes what a webhook's request kept, a minute
     * on, once that request has let the order's lock go (the event would
     * find the lock held, and leave the close to a read-back); the next
     * read-back does it otherwise. One still to run is enough: WP-Cron takes
     * an event off its list before it runs it.
     */
    private static function queue_close($order_id)
    {
        $refused = '';
        try {
            if (wp_next_scheduled(self::CLOSE_HOOK, [$order_id]) === false) {
                $queued = wp_schedule_single_event(time() + self::CLOSE_DELAY, self::CLOSE_HOOK, [$order_id], true);
                if ($queued !== true) {
                    $refused = is_wp_error($queued) ? $queued->get_error_message() : 'WP-Cron did not take it';
                }
            }
        } catch (Throwable $e) {
            $refused = $e->getMessage();
        }
        if ($refused !== '') {
            Orboni_LP_Log::error(sprintf('Order %d: the close of its other pages could not be queued, so the next check does it: %s', $order_id, $refused));
            self::check_again($order_id);
        }
    }

    /** WP-Cron's: the pages a webhook's request kept to close. */
    public static function close_queued($order_id)
    {
        if (Orboni_LP_Settings::secret_key() !== '') {
            self::close_kept((int) $order_id);
        }
    }

    /**
     * The pages a busy request kept to close, closed now, under the order's
     * lock, the order completed or not. Only the rows read before the close
     * are deleted, by their value, once it is done: one another request adds
     * meanwhile stays for the next read-back, and so do they all when the
     * close fails.
     */
    private static function close_kept($order_id)
    {
        wp_cache_delete($order_id, 'post_meta');
        if (! get_post_meta($order_id, self::META_CLOSE, false)) {
            return;
        }
        $lock = 'orboni_learnpress_lock_'.$order_id;
        if (! Orboni_LP_Lock::take($lock)) {
            self::check_again($order_id);

            return;
        }
        $failed = false;
        try {
            wp_cache_delete($order_id, 'post_meta');
            $rows = (array) get_post_meta($order_id, self::META_CLOSE, false);
            if ($rows !== []) {
                self::close_what($order_id);
                foreach ($rows as $raw) {
                    delete_post_meta($order_id, self::META_CLOSE, wp_slash((string) $raw));
                }
            }
        } catch (Throwable $e) {
            $failed = true;
            Orboni_LP_Log::error(sprintf('Order %d: pages kept to close were not closed, so they stay kept: %s', $order_id, $e->getMessage()));
        } finally {
            Orboni_LP_Lock::release($lock);
        }
        if ($failed) {
            self::check_again($order_id);
        }
    }

    /**
     * Each page of a completed order but the one that paid it, that nobody
     * may be paying as Orboni shows it now, closed. A page last read back
     * paid or run out is final at Orboni, and not asked about. Asked once
     * each, with a short wait, as when an order is cancelled.
     */
    private static function close_what($order_id)
    {
        $secret = Orboni_LP_Settings::secret_key();
        $order = $secret !== '' ? self::get($order_id) : null;
        if (! $order) {
            return;
        }
        wp_cache_delete($order_id, 'post_meta');
        [, $paid_by] = self::step($order_id);
        $states = self::states($order_id);
        $api = new Orboni_LP_Api($secret, true);
        foreach (array_slice(self::sessions($order_id), -self::PAGES_READ) as $id) {
            $was = explode(':', (string) ($states[$id] ?? ''))[0];
            if ($id === $paid_by || $was === 'complete' || $was === 'expired') {
                continue;
            }
            $session = $api->get_session($id);
            if (is_wp_error($session)) {
                if (! Orboni_LP_Gateway::not_found($session)) {
                    Orboni_LP_Log::error(sprintf('Order %d: session %s could not be read to close it: %s', $order_id, $id, $session->get_error_message()));
                    self::note($order, sprintf(
                        /* translators: %s: Orboni checkout session id */
                        __('This order is completed, but its Orboni payment page %s could not be read, so it was not closed. Check it in the Orboni dashboard, and close it there unless a payment is on its way on it.', 'orboni-for-learnpress'),
                        $id
                    ));
                }

                continue;
            }
            if (! self::untouched($order, $session)) {
                continue;
            }
            $closed = $api->expire_session($id);
            if (is_wp_error($closed)) {
                if (! Orboni_LP_Gateway::not_found($closed)) {
                    Orboni_LP_Log::error(sprintf('Order %d: session %s could not be closed: %s', $order_id, $id, $closed->get_error_message()));
                    self::note($order, sprintf(
                        /* translators: %s: Orboni checkout session id */
                        __('This order is completed, but its Orboni payment page %s could not be closed. Close it in the Orboni dashboard unless a payment is on its way on it.', 'orboni-for-learnpress'),
                        $id
                    ));
                }

                continue;
            }
            // Orboni answers a page it would not close as it is: only closed_at says it was.
            if (! empty($closed['closed_at'])) {
                Orboni_LP_Log::info(sprintf('Order %d: completed, so session %s was closed.', $order_id, $id));
                self::note($order, sprintf(
                    /* translators: %s: Orboni checkout session id */
                    __('This order is completed, so its Orboni payment page %s, where nothing was paid and no coin was chosen, was closed: it can no longer be paid as well.', 'orboni-for-learnpress'),
                    $id
                ));
            }
        }
    }

    /**
     * The order's newest pages read back and applied now, the oldest of them
     * first.
     *
     * @return bool false when one of them could not be (Orboni did not
     *              answer, another request has the order, a step failed)
     */
    public static function read_back($order_id)
    {
        $read = true;
        foreach (array_slice(self::sessions($order_id), -self::PAGES_READ) as $id) {
            [$result] = self::sync($order_id, $id);
            $read = $read && in_array($result, ['applied', 'duplicate', 'gone'], true);
        }

        return $read;
    }

    /**
     * How far the order's payment got, and the page that paid it; two
     * empty strings while none has.
     *
     * @return array{0: string, 1: string}
     */
    private static function step($order_id)
    {
        $parts = explode(' ', (string) self::meta($order_id, self::META_STEP), 2);
        if (count($parts) !== 2 || ! in_array($parts[0], [self::PAYING, self::PAID, self::REVERSING, self::REVERSED_STEP], true)) {
            return ['', ''];
        }

        return $parts;
    }

    /** Paid or taken back, with a step LearnPress has not done yet. */
    public static function unfinished($order_id)
    {
        return in_array(self::step($order_id)[0], [self::PAYING, self::REVERSING], true);
    }

    /** @return array<string, string> by page */
    private static function states($order_id)
    {
        $kept = self::meta($order_id, self::META_STATE);

        return is_array($kept) ? $kept : [];
    }

    /** @param  array<string, mixed>  $session */
    private static function state(array $session)
    {
        return ($session['status'] ?? '').':'.($session['payment_status'] ?? '');
    }

    /** @param  array<string, mixed>  $session */
    private static function set_state($order_id, array $session)
    {
        $states = self::states($order_id);
        $states[(string) $session['id']] = self::state($session);
        self::set_meta($order_id, self::META_STATE, $states);
    }

    /**
     * Money arrived, or is on its way, on one of the order's pages: a
     * payment that completes the order by itself once it is final. Part of
     * the amount on a page that closed does not: the site settles it.
     */
    public static function waiting($order_id)
    {
        return self::waiting_pages($order_id) !== [];
    }

    /** @return list<string> the pages {@see waiting()} sees money on */
    public static function waiting_pages($order_id)
    {
        $pages = [];
        foreach (self::states($order_id) as $page => $state) {
            [$status, $payment] = array_pad(explode(':', $state, 2), 2, '');
            if (in_array($payment, ['processing', 'held', 'paid'], true) || ($payment === 'partially_paid' && $status !== 'expired')) {
                $pages[] = (string) $page;
            }
        }

        return $pages;
    }

    /** One of the order's pages closed with part of the amount paid: the student is to settle it with the site. */
    public static function part_paid_closed($order_id)
    {
        return in_array('expired:partially_paid', self::states($order_id), true);
    }

    /**
     * The order's current payment page is open, as far as the site knows
     * without asking Orboni: made, not past its end, and not read back closed
     * or paid. Past its end, Orboni may still complete a late payment on it
     * for a day; however the order turns Cancelled, such a page is closed too
     * ({@see cancelled()}), so that money is held for the merchant's review
     * instead of completing a cancelled order. Money Orboni saw on it since
     * the last read-back is not known here: the student's Cancel reads the
     * pages back first while that day lasts ({@see late()}).
     */
    public static function page_open($order_id)
    {
        $id = (string) self::meta($order_id, self::META_SESSION);
        if ($id === '' || (int) self::meta($order_id, self::META_EXPIRES) <= time()) {
            return false;
        }
        $state = (string) (self::states($order_id)[$id] ?? '');

        return strpos($state, 'expired:') !== 0 && strpos($state, 'complete:') !== 0;
    }

    /**
     * A page read back with a coin chosen on it is kept with its end; one
     * read back closed (in the Orboni dashboard, by a cancel) is dropped,
     * since whatever arrives there is held for review.
     *
     * @param  array<string, mixed>  $session
     */
    private static function coin_seen($order_id, array $session)
    {
        $id = (string) ($session['id'] ?? '');
        $coins = self::meta($order_id, self::META_COINS);
        $coins = is_array($coins) ? $coins : [];
        if ($id === '' || (empty($session['payment']) && ! isset($coins[$id]))) {
            return;
        }
        $ends = empty($session['closed_at']) && ! empty($session['payment']) ? (int) ($session['expires_at'] ?? 0) : null;
        if ($ends !== null && ($session['status'] ?? '') === 'open') {
            // Still open past its time (Orboni holds a page open while a network cannot be read): open now.
            $ends = max($ends, time());
        }
        if ($ends !== null && isset($coins[$id])) {
            // Never earlier than it was kept: a page held open past its time and run out since keeps the later end.
            $ends = max($ends, (int) $coins[$id]);
        }
        if (($coins[$id] ?? null) === $ends) {
            return;
        }
        if ($ends === null) {
            unset($coins[$id]);
        } else {
            $coins[$id] = $ends;
        }
        self::set_meta($order_id, self::META_COINS, array_slice($coins, -self::PAGES_READ, null, true));
    }

    /**
     * One of the order's pages had a coin chosen on it, as last read back,
     * and is open or ended less than COIN_SECONDS ago: an address was
     * shown, and a transfer the student sent from an exchange may not be
     * seen yet.
     */
    public static function coin_waits($order_id)
    {
        $coins = self::meta($order_id, self::META_COINS);
        foreach (is_array($coins) ? $coins : [] as $ends) {
            if ((int) $ends > time() - self::COIN_SECONDS) {
                return true;
            }
        }

        return false;
    }

    /**
     * The order's newest page ended less than LATE_HOURS ago, or has not
     * ended: Orboni may still take a payment on it, or have seen one since
     * it was last read back.
     */
    public static function late($order_id)
    {
        return (int) self::meta($order_id, self::META_EXPIRES) > time() - self::LATE_HOURS * HOUR_IN_SECONDS;
    }

    /**
     * An order turned Cancelled (LearnPress's Cancel, an admin, another
     * plugin): its pages that can still be paid are closed at Orboni — the
     * open ones, and those that ran out less than a day ago, on which Orboni
     * would still complete a late payment. Money that still arrives on a
     * closed page is held for the merchant's review in the Orboni dashboard,
     * never completed; a page paid meanwhile stays paid, and the webhook or a
     * check says so on the order.
     *
     * Never a page money is on its way to: closed, a payment sent in time
     * would be held too. LearnPress has cancelled the order by now, so that
     * page is left as it is, and a note names it. Nor one that cannot be read
     * just now: a note asks the merchant to look at it, and nothing tries
     * again. A page seen run out, of an order whose newest page ended over
     * LATE_HOURS ago, cannot be paid any more and is not asked about, so
     * cancelling old orders in bulk reads nothing. Each page is asked once,
     * with a short wait, inside the request that cancels: once Orboni is not
     * reached, no other page of that request is asked, and each page left
     * unread gets its note.
     *
     * @param  int  $order_id
     */
    public static function cancelled($order_id)
    {
        $order_id = (int) $order_id;
        if (self::sessions($order_id) === [] || Orboni_LP_Settings::secret_key() === '') {
            return;
        }

        $order = self::get($order_id);
        if (! $order) {
            return;
        }
        $api = new Orboni_LP_Api(Orboni_LP_Settings::secret_key(), true);
        $states = self::states($order_id);
        $ended = ! self::late($order_id);
        foreach (array_slice(self::sessions($order_id), -self::PAGES_READ) as $id) {
            $state = (string) ($states[$id] ?? '');
            if (strpos($state, 'complete:') === 0 || ($ended && strpos($state, 'expired:') === 0)) {
                continue;
            }
            $session = $api->get_session($id);
            if (is_wp_error($session)) {
                // Orboni has no such page: nothing to close.
                if (! Orboni_LP_Gateway::not_found($session)) {
                    Orboni_LP_Log::error(sprintf('Order %d: cancelled, but session %s could not be read: %s', $order_id, $id, $session->get_error_message()));
                    self::note($order_id, sprintf(
                        /* translators: %s: Orboni checkout session id */
                        __('The order was cancelled, but its Orboni payment page %s could not be checked, so it was not closed. Check it in the Orboni dashboard, and close it there if it can still be paid.', 'orboni-for-learnpress'),
                        $id
                    ));
                }

                continue;
            }
            if (! self::belongs($order, $session)) {
                // Another site's or another order's, such as a copy of this site's database: never closed from here.
                Orboni_LP_Log::error(sprintf('Order %d: cancelled, but session %s is not this order\'s, so it was not closed.', $order_id, $id));

                continue;
            }
            if (self::money_on_its_way($session)) {
                self::note($order_id, sprintf(
                    /* translators: %s: Orboni checkout session id */
                    __('The order was cancelled, but money for it is on its way to, or has arrived on, its Orboni payment page %s, which was left as it is, so that payment is not held for review. Check it in the Orboni dashboard.', 'orboni-for-learnpress'),
                    $id
                ));

                continue;
            }
            if (! self::payable($session)) {
                continue;
            }
            $closed = $api->expire_session($id);
            if (is_wp_error($closed)) {
                if (! Orboni_LP_Gateway::not_found($closed)) {
                    Orboni_LP_Log::error(sprintf('Order %d: cancelled, but session %s could not be closed: %s', $order_id, $id, $closed->get_error_message()));
                    self::note($order_id, sprintf(
                        /* translators: %s: Orboni checkout session id */
                        __('The order was cancelled, but its Orboni payment page %s could not be closed. Close it in the Orboni dashboard, so it cannot be paid.', 'orboni-for-learnpress'),
                        $id
                    ));
                }

                continue;
            }
            // Orboni leaves a page it cannot close as it is: said only once it is closed.
            if (($closed['status'] ?? '') === 'expired' && ! empty($closed['closed_at'])) {
                self::note($order_id, sprintf(
                    /* translators: %s: Orboni checkout session id */
                    __('The order was cancelled: its Orboni payment page %s is closed, so it can no longer be paid. A payment that still arrives on it is held for your review in the Orboni dashboard.', 'orboni-for-learnpress'),
                    $id
                ));
            }
        }
    }

    /**
     * A page Orboni may still complete a payment on: open, or ran out less
     * than LATE_HOURS ago and not closed since; not one held for the
     * merchant's review, which Orboni does not close.
     *
     * @param  array<string, mixed>  $session
     */
    private static function payable(array $session)
    {
        $status = (string) ($session['status'] ?? '');

        return empty($session['needs_review']) && ($status === 'open'
            || ($status === 'expired' && empty($session['closed_at']) && (int) ($session['expires_at'] ?? 0) > time() - self::LATE_HOURS * HOUR_IN_SECONDS));
    }

    /**
     * Money on its way on the page, at any age (processing), part of it on a
     * page still open, or all of it there and not recorded yet: a page that
     * is never closed.
     *
     * @param  array<string, mixed>  $session
     */
    private static function money_on_its_way(array $session)
    {
        $status = (string) ($session['status'] ?? '');
        $payment = (string) ($session['payment_status'] ?? '');

        return $payment === 'processing' || ($payment === 'partially_paid' && $status === 'open') || ($status === 'complete' && $payment === 'paid');
    }

    /**
     * This order's session: made for it by this site. The webhook checks the
     * same before reading anything back, and a session read back is checked
     * again here.
     *
     * @param  LP_Order  $order
     * @param  array<string, mixed>  $session
     */
    public static function belongs($order, array $session)
    {
        $id = (string) ($session['id'] ?? '');
        $order_id = (int) $order->get_id();

        return $id !== ''
            && in_array($id, self::sessions($order_id), true)
            && (string) ($session['client_reference_id'] ?? '') === (string) $order_id
            && Orboni_LP_Settings::is_site(((array) ($session['metadata'] ?? []))['learnpress_site'] ?? '');
    }

    /**
     * A page of this order that nobody may be paying, as Orboni shows it
     * now: open, nothing paid, within its time, and no coin chosen on it. A
     * coin chosen means an address was shown, and the student may have sent
     * to it from an exchange; Orboni's page chooses the coin by itself when
     * it offers only one.
     *
     * @param  LP_Order  $order
     * @param  mixed  $session
     */
    public static function untouched($order, $session)
    {
        return is_array($session) && self::belongs($order, $session)
            && ($session['status'] ?? '') === 'open' && ($session['payment_status'] ?? '') === 'unpaid'
            && (int) ($session['expires_at'] ?? 0) > time()
            && array_key_exists('payment', $session) && $session['payment'] === null;
    }

    /**
     * A page of this order, open with nothing paid, with a coin chosen on
     * it: the student may be paying it.
     *
     * @param  LP_Order  $order
     * @param  mixed  $session
     */
    public static function picking($order, $session)
    {
        return is_array($session) && self::belongs($order, $session)
            && ($session['status'] ?? '') === 'open' && ($session['payment_status'] ?? '') === 'unpaid'
            && ! empty($session['payment']);
    }

    /**
     * The back link left this page open for the coin chosen on it: true the
     * first time, so its note is written once however often the student
     * comes back by it.
     */
    public static function spare($order_id, $session_id)
    {
        wp_cache_delete((int) $order_id, 'post_meta');
        $spared = self::meta($order_id, self::META_SPARED);
        $spared = is_array($spared) ? array_values(array_filter($spared, 'is_string')) : [];
        if (in_array((string) $session_id, $spared, true)) {
            return false;
        }
        $spared[] = (string) $session_id;
        self::set_meta($order_id, self::META_SPARED, array_slice($spared, -self::PAGES_READ));

        return true;
    }

    /**
     * @param  LP_Order  $order
     * @param  array<string, mixed>  $session  Orboni's checkout session object
     * @param  string  $event  the webhook's type, when a webhook brought it
     */
    private static function apply($order, array $session, $event = '')
    {
        $order_id = (int) $order->get_id();
        $id = (string) ($session['id'] ?? '');
        if (! self::belongs($order, $session)) {
            Orboni_LP_Log::error(sprintf('Order %d: session %s is not this order\'s; left alone.', $order_id, $id));

            return;
        }
        // Only a page of this order's keeps its Cancel away.
        self::coin_seen($order_id, $session);

        $payment = (string) ($session['payment_status'] ?? '');
        $state = self::state($session);
        $paid_here = $state === 'complete:paid';

        [$step, $paid_by] = self::step($order_id);
        if ($paid_by !== '') {
            self::follow($order, $session, $event, $step, $paid_by);

            return;
        }

        if ((self::states($order_id)[$id] ?? '') === $state) {
            return;
        }

        if (! in_array(self::status($order_id), ['pending', 'processing'], true)) {
            // Completed another way, cancelled or failed in the admin, or trashed: not
            // changed by itself. Money that arrives anyway is said.
            if ($paid_here || in_array($payment, ['processing', 'partially_paid', 'held'], true)) {
                self::left_alone($order, $session);
            } else {
                self::vanished($order, $session, __('This order does not wait for it: nothing is to be sent back for it.', 'orboni-for-learnpress'));
            }
        } elseif ($paid_here) {
            if (! self::complete($order, $session)) {
                return;
            }
        } else {
            self::note_unpaid($order, $session);
        }

        self::set_state($order_id, $session);
    }

    /**
     * Money arrived for an order that is not waiting for it.
     *
     * @param  LP_Order  $order
     * @param  array<string, mixed>  $session
     */
    private static function left_alone($order, array $session)
    {
        $status = self::status($order->get_id());
        $payment = (string) ($session['payment_status'] ?? '');
        if ($status === 'completed') {
            // Completed by hand, as an admin does who has seen this money, or paid another way.
            $text = sprintf(
                /* translators: 1: Orboni session id, 2: the amount received, with its currency */
                __('A payment arrived on Orboni session %1$s (%2$s received) for this order, which was completed by hand or paid another way before this payment was recorded. Check whether the student also paid another way before sending anything back.', 'orboni-for-learnpress'),
                (string) $session['id'],
                self::money($session, 'amount_received')
            );
        } else {
            $text = sprintf(
                /* translators: 1: Orboni session id, 2: the amount received, with its currency, 3: the order's status, e.g. "Cancelled" */
                __('A payment arrived on Orboni session %1$s (%2$s received) for this order, which is %3$s. It was left as it is: send the money back from your wallet, or record the payment by hand.', 'orboni-for-learnpress'),
                (string) $session['id'],
                self::money($session, 'amount_received'),
                LP_Order::get_status_label($status)
            );
            Orboni_LP_Log::error(sprintf('Order %d: paid on session %s while %s.', $order->get_id(), $session['id'], $status));
        }
        self::note($order, $text);
        // Money that came and is the site's to settle: held, part of it, or all of it.
        if (in_array($payment, ['held', 'partially_paid', 'paid'], true)) {
            self::alert($order->get_id(), 'alone:'.$session['id'].':'.$payment, $text);
        }
    }

    /**
     * The line for a session that has not paid the order.
     *
     * @param  LP_Order  $order
     * @param  array<string, mixed>  $session
     */
    private static function note_unpaid($order, array $session)
    {
        $status = (string) ($session['status'] ?? '');
        $payment = (string) ($session['payment_status'] ?? '');

        switch ($payment) {
            case 'processing':
                self::note($order, __('A payment is on the chain and waiting for confirmations. The order will be completed by itself once it is final.', 'orboni-for-learnpress'));

                return;

            case 'partially_paid':
                self::note($order, $status === 'expired'
                    ? sprintf(
                        /* translators: 1: the amount received, 2: the amount due, each with its currency, e.g. "25.00 EUR" */
                        __('The payment page closed partly paid: %1$s of %2$s arrived in your wallet. Settle it with the student (send the rest back or ask for the difference); Orboni will not complete this order.', 'orboni-for-learnpress'),
                        self::money($session, 'amount_received'),
                        self::money($session, 'amount_due')
                    )
                    : sprintf(
                        /* translators: 1: the amount received, 2: the amount due, each with its currency, e.g. "25.00 EUR" */
                        __('Partly paid so far: %1$s of %2$s. The payment page asks the student for the rest.', 'orboni-for-learnpress'),
                        self::money($session, 'amount_received'),
                        self::money($session, 'amount_due')
                    ));

                return;

            case 'held':
                self::note($order, sprintf(
                    /* translators: %s: why Orboni held the payment, e.g. "late" or "overpaid" */
                    __('The money is in your wallet but held for your review in the Orboni dashboard (reason: %s). Accept it there and this order is completed.', 'orboni-for-learnpress'),
                    (string) ($session['review_reason'] ?? '—')
                ));

                return;
        }

        self::vanished($order, $session, __('The order still waits for its payment.', 'orboni-for-learnpress'));

        if ($status === 'expired' && $payment === 'unpaid' && (string) self::meta($order->get_id(), self::META_SESSION) === (string) $session['id']) {
            self::note($order, __('The Orboni payment page expired with nothing paid. The order stays Pending: the student can pay it from its "Pay with crypto" link (in their profile\'s orders, or on the order\'s page), or buy the course again.', 'orboni-for-learnpress'));
        }
    }

    /**
     * Money a page had, on its way, held, part paid or paid short, that
     * Orboni now shows unpaid: it left the chain or never confirmed. Judged
     * by the page as just read; its state as last applied only says what
     * money was on it (`paid`: a page that paid less than the order came to,
     * refused, or a page paid as well). A note, and one email to the site's
     * admin.
     *
     * @param  LP_Order  $order
     * @param  array<string, mixed>  $session
     * @param  string  $then  what it means for the order
     * @return bool whether it was so
     */
    private static function vanished($order, array $session, $then)
    {
        $order_id = (int) $order->get_id();
        $id = (string) $session['id'];
        $was = (string) (explode(':', (string) (self::states($order_id)[$id] ?? ''))[1] ?? '');
        if ((string) ($session['payment_status'] ?? '') !== 'unpaid' || ! in_array($was, ['processing', 'held', 'partially_paid', 'paid'], true)) {
            return false;
        }
        $text = sprintf(
            /* translators: %s: Orboni checkout session id */
            __('The money that was on its way to Orboni payment page %s, or that arrived on it, is no longer on the chain, or was never confirmed: nothing is paid on that page now.', 'orboni-for-learnpress'),
            $id
        ).' '.$then;
        self::note($order, $text);
        self::alert($order_id, 'vanished:'.$id.':'.$was, $text);

        return true;
    }

    /**
     * Paid in full: the page that paid it saved first, then the order
     * completed and the student enrolled.
     *
     * @param  LP_Order  $order
     * @param  array<string, mixed>  $session
     * @return bool false when the state is kept already
     *
     * @throws RuntimeException when LearnPress did not do a step
     */
    private static function complete($order, array $session)
    {
        $order_id = (int) $order->get_id();
        $id = (string) $session['id'];
        $currency = strtoupper((string) $order->get_currency());
        $asked = (int) ($session['amount_total'] ?? 0);
        $asked_in = strtoupper((string) ($session['currency'] ?? ''));
        $due = Orboni_LP_Settings::minor((float) $order->get_total(), $currency);

        // The order costs more than this page asked (its total changed in the admin, the currency changed).
        if ($asked_in !== $currency || $asked < $due) {
            self::note($order, sprintf(
                /* translators: 1: the amount the session asked, with its currency, 2: the order's total, with its currency */
                __('Orboni completed a payment of %1$s, but this order totals %2$s. Check it before completing the order by hand.', 'orboni-for-learnpress'),
                Orboni_LP_Settings::format_minor($asked, $asked_in),
                Orboni_LP_Settings::format_minor($due, $currency)
            ));
            Orboni_LP_Log::error(sprintf('Order %d: session %s paid %d %s, the order totals %d %s.', $order_id, $id, $asked, $asked_in, $due, $currency));

            return true;
        }

        self::reach($order_id, self::PAYING, $id);
        self::note($order, self::paid_note($session));
        self::grant($order_id, $session);

        return false;
    }

    /**
     * What is left of a paid order: Completed, on which LearnPress enrols
     * its student, then whichever of these it did not do.
     *
     * @param  array<string, mixed>  $session
     *
     * @throws RuntimeException when one of them is still not done
     */
    private static function grant($order_id, array $session)
    {
        $id = (string) $session['id'];
        $order = self::get($order_id);
        $status = self::status($order_id);
        if ($status !== 'completed') {
            if (in_array($status, ['pending', 'processing'], true)) {
                $order->payment_complete($id);
            } else {
                $order->update_status('completed');
            }
        }

        $missing = [];
        if (self::status($order_id) === 'completed') {
            if ((string) self::meta($order_id, '_transaction_id') !== $id) {
                // The page that paid it, where LearnPress shows a payment's reference.
                self::set_meta($order_id, '_transaction_id', $id);
            }
            $missing = self::to_enrol($order_id);
            if ($missing !== [] && ! isset(self::$stepped[$order_id])) {
                // LearnPress's step failed in an earlier request: gone over again, as it goes over a completed order.
                self::$stepped[$order_id] = true;
                LP_User_Factory::update_user_items($order_id, LP_ORDER_PENDING, LP_ORDER_COMPLETED);
                $missing = self::to_enrol($order_id);
            }
        }

        if (self::status($order_id) !== 'completed') {
            throw new RuntimeException('LearnPress did not complete the paid order.');
        }
        // LearnPress meant to enrol: its filter said so, or the enrolment is this
        // order's own, ended, which it gives back without asking its filter.
        $ended = self::ended_here($order_id);
        $failed = array_filter($missing, static function ($course_id) use ($order_id, $ended) {
            return (self::$wanted[$order_id][$course_id] ?? false) || in_array($course_id, $ended, true);
        });
        if ($failed !== []) {
            throw new RuntimeException('LearnPress did not save the student\'s enrolment.');
        }
        if ($missing !== []) {
            // LearnPress chose to give none: a course full or deleted, or one it does not sell to guests.
            self::note($order_id, sprintf(
                /* translators: %s: course titles, comma-separated */
                __('The order is completed, but LearnPress gave no enrolment in %s (a course full, deleted, or not open to this student). Enrol the student by hand if they should have one.', 'orboni-for-learnpress'),
                implode(', ', array_map(static function ($course_id) {
                    $title = get_the_title($course_id);

                    return $title !== '' ? $title : '#'.$course_id;
                }, $missing))
            ));
        }

        self::settle($order_id, self::PAID, $session);
        Orboni_LP_Log::info(sprintf('Order %d: paid by session %s.', $order_id, $id));
    }

    /**
     * What is left of taking a paid order back: Failed, on which LearnPress
     * ends the enrolment this order gave, then whichever of these it did not
     * do.
     *
     * @param  array<string, mixed>  $session
     *
     * @throws RuntimeException when one of them is still not done
     */
    private static function take_back($order_id, array $session)
    {
        if (self::status($order_id) === 'completed') {
            self::get($order_id)->update_status('failed');
        }

        $left = [];
        if (self::status($order_id) !== 'completed') {
            $left = self::to_unenrol($order_id);
            if ($left !== [] && ! isset(self::$stepped[$order_id])) {
                self::$stepped[$order_id] = true;
                LP_User_Factory::update_user_items($order_id, LP_ORDER_COMPLETED, LP_ORDER_FAILED);
                $left = self::to_unenrol($order_id);
            }
        }

        if (self::status($order_id) === 'completed' || $left !== []) {
            throw new RuntimeException('LearnPress did not take the reversed order back.');
        }

        self::settle($order_id, self::REVERSED_STEP, $session);
    }

    /**
     * The order's courses its students are not enrolled in by it: no
     * enrolment, or one this order gave that was ended. One a later order
     * gave counts, as LearnPress counts it.
     *
     * @return list<int>
     */
    private static function to_enrol($order_id)
    {
        $missing = [];
        foreach (self::enrolments($order_id) as $course_id => $rows) {
            $active = false;
            foreach ($rows as $row) {
                $ref = (int) $row->ref_id;
                if ($ref > $order_id || ($ref === $order_id && (string) $row->status !== 'cancel')) {
                    $active = true;
                }
            }
            if (! $active) {
                $missing[] = (int) $course_id;
            }
        }

        return $missing;
    }

    /**
     * The order's courses where a signed-in student's enrolment is this
     * order's own and ended: LearnPress gives it back whenever the order is
     * completed again (4.4.0+), so one still ended is a step that failed.
     *
     * @return list<int>
     */
    private static function ended_here($order_id)
    {
        $ended = [];
        foreach (self::enrolments($order_id) as $course_id => $rows) {
            foreach ($rows as $row) {
                if ((int) $row->user_id > 0 && (int) $row->ref_id === (int) $order_id && (string) $row->status === 'cancel') {
                    $ended[] = (int) $course_id;
                }
            }
        }

        return array_values(array_unique($ended));
    }

    /**
     * The order's courses whose enrolment this order gave and still gives.
     *
     * @return list<int>
     */
    private static function to_unenrol($order_id)
    {
        $left = [];
        foreach (self::enrolments($order_id) as $course_id => $rows) {
            foreach ($rows as $row) {
                if ((int) $row->ref_id === $order_id && (string) $row->status !== 'cancel') {
                    $left[] = (int) $course_id;
                }
            }
        }

        return array_values(array_unique($left));
    }

    /**
     * The enrolments in the order's courses of its students, read from
     * LearnPress's table as it is now: a guest's by the email of the order
     * that gave it, as LearnPress finds them.
     *
     * @return array<int, list<object>> by course; a course with an empty list for each student without one
     */
    private static function enrolments($order_id)
    {
        global $wpdb;

        $order = self::get($order_id);
        if (! $order) {
            return [];
        }
        $found = [];
        foreach ((array) $order->get_all_items() as $item) {
            if (($item['item_type'] ?? '') !== LP_COURSE_CPT || empty($item['item_id'])) {
                continue;
            }
            $course_id = (int) $item['item_id'];
            foreach ($order->get_users() as $user_id) {
                if ((int) $user_id > 0) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- LearnPress's own table, read as it is now to check its step.
                    $rows = $wpdb->get_results($wpdb->prepare("SELECT user_id, ref_id, status FROM {$wpdb->prefix}learnpress_user_items WHERE user_id = %d AND item_id = %d AND item_type = %s", (int) $user_id, $course_id, LP_COURSE_CPT));
                } else {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- LearnPress's own table, read as it is now to check its step; a guest's by the email of the order that gave it, as LearnPress finds them.
                    $rows = $wpdb->get_results($wpdb->prepare("SELECT ui.user_id, ui.ref_id, ui.status FROM {$wpdb->prefix}learnpress_user_items ui INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = ui.ref_id AND pm.meta_key = '_checkout_email' WHERE ui.user_id = 0 AND ui.item_id = %d AND ui.item_type = %s AND pm.meta_value = %s", $course_id, LP_COURSE_CPT, (string) $order->get_user_email()));
                }
                $found[$course_id] = array_merge($found[$course_id] ?? [], is_array($rows) ? $rows : []);
            }
        }

        return $found;
    }

    /** @throws RuntimeException when it was not saved */
    private static function reach($order_id, $step, $session_id)
    {
        $value = $step.' '.$session_id;
        self::set_meta($order_id, self::META_STEP, $value);
        wp_cache_delete($order_id, 'post_meta');
        if ((string) self::meta($order_id, self::META_STEP) !== $value) {
            throw new RuntimeException('The order\'s step was not saved.');
        }
    }

    /**
     * Paid, or taken back, all of it: read again for two days.
     *
     * @param  array<string, mixed>  $session
     */
    private static function settle($order_id, $step, array $session)
    {
        self::reach($order_id, $step, (string) $session['id']);
        self::set_state($order_id, $session);
        self::schedule_at($order_id, array_map(static function ($minutes) {
            return time() + $minutes * MINUTE_IN_SECONDS;
        }, self::CHECK_AFTER_PAID));
        // A close kept and not queued (WP-Cron refused it) is not left to the first of those, an hour on.
        wp_cache_delete((int) $order_id, 'post_meta');
        if (get_post_meta((int) $order_id, self::META_CLOSE, false) && wp_next_scheduled(self::CLOSE_HOOK, [(int) $order_id]) === false) {
            self::check_again((int) $order_id);
        }
    }

    /**
     * An order a page paid: the rest of a step that failed, its money gone
     * or back, and money on another page.
     *
     * @param  LP_Order  $order
     * @param  array<string, mixed>  $session
     * @param  string  $step  how far the order's payment got
     * @param  string  $paid_by  the page that paid it
     *
     * @throws RuntimeException when LearnPress did not do a step
     */
    private static function follow($order, array $session, $event, $step, $paid_by)
    {
        $order_id = (int) $order->get_id();
        $id = (string) $session['id'];
        $state = self::state($session);
        $paid_here = $state === 'complete:paid';
        $new = (self::states($order_id)[$id] ?? '') !== $state;
        $status = self::status($order_id);

        if ($paid_by === $id) {
            $left = ! $paid_here && ($event === self::REVERSED || ($session['review_reason'] ?? '') === 'reversed');
            $grant = $paid_here && in_array($step, [self::PAYING, self::REVERSING, self::REVERSED_STEP], true);
            $take_back = ! $paid_here && ($step === self::REVERSING || ($left && in_array($step, [self::PAYING, self::PAID], true)));

            if (! in_array($status, ['pending', 'processing', 'completed', 'failed'], true)) {
                // Cancelled, refunded or trashed by an admin meanwhile: left so. Money that
                // came back, or left, is said, before anyone sends back what never came.
                if ($grant && $new) {
                    self::left_alone($order, $session);
                    self::set_state($order_id, $session);
                } elseif ($left && $new) {
                    self::note($order, sprintf(
                        /* translators: %s: the amount still counted as received, with its currency */
                        __('Orboni reports that money which paid this order left the chain (a reorganisation or a double spend); %s still counts as received. The order was left as it is.', 'orboni-for-learnpress'),
                        self::money($session, 'amount_received')
                    ));
                    self::set_state($order_id, $session);
                    Orboni_LP_Log::error(sprintf('Order %d: payment reversed on session %s, the order left as it is.', $order_id, $id));
                }
            } elseif ($grant) {
                if ($step !== self::PAYING) {
                    self::note($order, sprintf(
                        /* translators: %s: Orboni session id */
                        __('Orboni shows session %s paid in full again: the order is completed again.', 'orboni-for-learnpress'),
                        $id
                    ));
                    self::reach($order_id, self::PAYING, $id);
                }
                self::grant($order_id, $session);
            } elseif ($take_back) {
                if ($step !== self::REVERSING) {
                    self::note($order, sprintf(
                        /* translators: %s: the amount still counted as received, with its currency */
                        __('Orboni reports that money which paid this order left the chain (a reorganisation or a double spend); %s still counts as received. The order is marked Failed and the enrolment ended until the Orboni dashboard shows it paid again.', 'orboni-for-learnpress'),
                        self::money($session, 'amount_received')
                    ));
                    Orboni_LP_Log::error(sprintf('Order %d: payment reversed on session %s.', $order_id, $id));
                    self::reach($order_id, self::REVERSING, $id);
                }
                self::take_back($order_id, $session);
            }

            if ($event === self::EXTRA) {
                $text = sprintf(
                    /* translators: %s: the amount received in all, with its currency */
                    __('More money arrived after this order was paid: %s received in all. Orboni does not complete an order twice; send the difference back from your wallet if the student asks.', 'orboni-for-learnpress'),
                    self::money($session, 'amount_received')
                );
                self::note($order, $text);
                self::alert($order_id, 'extra:'.$id, $text);
            }

            return;
        }

        if ($paid_here && $new) {
            if ($step === self::REVERSING) {
                throw new RuntimeException('Its first payment, which left the chain, is still being taken back.');
            }
            if ($step === self::REVERSED_STEP && in_array($status, ['pending', 'processing', 'failed'], true)) {
                // The money that paid it first is gone: this pays it now.
                if (self::complete($order, $session)) {
                    self::set_state($order_id, $session);
                }

                return;
            }

            // Another of the order's sessions paid too.
            $text = sprintf(
                /* translators: 1: Orboni session id, 2: the amount received, with its currency */
                __('This order was already paid, and another payment page (%1$s) was paid as well: %2$s. Send it back to the student from your wallet.', 'orboni-for-learnpress'),
                $id,
                self::money($session, 'amount_received')
            );
            self::note($order, $text);
            self::set_state($order_id, $session);
            Orboni_LP_Log::error(sprintf('Order %d: paid twice, again by session %s.', $order_id, $id));
            self::alert($order_id, 'paid_twice:'.$id, $text);
        } elseif ($new) {
            self::money_elsewhere($order, $session, $step);
        }
    }

    /**
     * Money held for review, or part of a payment, on another page of an
     * order a page paid: a note, once a page and kind, and one email when
     * something is to be done. When a payment in full there would still
     * complete the order (taken back after the money that paid it left the
     * chain), part of it on a page still open is said as such: the page
     * asks for the rest, and nothing is to be sent back yet; held money is
     * said to complete it once accepted. What completes is left to its own
     * handling: "paid as well", or the order's payment.
     *
     * @param  LP_Order  $order
     * @param  array<string, mixed>  $session
     * @param  string  $step  how far the order's payment got
     */
    private static function money_elsewhere($order, array $session, $step)
    {
        $order_id = (int) $order->get_id();
        $id = (string) $session['id'];
        $payment = (string) ($session['payment_status'] ?? '');
        $status = self::status($order_id);
        // Taken back after the money that paid it left the chain: a payment in full here still completes it.
        $waits = in_array($step, [self::REVERSING, self::REVERSED_STEP], true) && in_array($status, ['pending', 'processing', 'failed'], true);
        if ($payment === 'unpaid') {
            // What was on that page left the chain or never confirmed: said, and nothing more to look for there.
            $then = $waits ? __('The order still waits for its payment.', 'orboni-for-learnpress') : __('This order does not wait for it: nothing is to be sent back for it.', 'orboni-for-learnpress');
            if (self::vanished($order, $session, $then)) {
                self::set_state($order_id, $session);
            }

            return;
        }
        if (! in_array($payment, ['processing', 'held', 'partially_paid'], true)) {
            return;
        }
        $kind = static function ($page, $payment) use ($waits) {
            if ($payment === 'processing' || $payment === 'held') {
                return $payment;
            }

            return $payment === 'partially_paid' ? ($page === 'open' && $waits ? 'asks' : 'back') : '';
        };
        [$was_status, $was_payment] = array_pad(explode(':', (string) (self::states($order_id)[$id] ?? ''), 2), 2, '');
        $now = $kind((string) ($session['status'] ?? ''), $payment);
        // Said once a kind: part paid while the page was open, then when it closed, is said again only when it changes what to do.
        if ($kind($was_status, $was_payment) !== $now) {
            $label = LP_Order::get_status_label($status);
            if ($now === 'processing') {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the order's status, e.g. "Completed" */
                    __('A payment is on its way to Orboni payment page %1$s of this order, which is %2$s.', 'orboni-for-learnpress'),
                    $id,
                    $label
                ).' '.($waits
                    ? __('Once it is final, it completes this order.', 'orboni-for-learnpress')
                    : __('It does not pay this order: once it is final, a note here says so.', 'orboni-for-learnpress'));
            } elseif ($now === 'held' && $waits) {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the order's status, e.g. "Failed", 3: the amount received, with its currency */
                    __('Money arrived on Orboni payment page %1$s of this order, which is %2$s: %3$s, held for your review in the Orboni dashboard. Accepted there, it completes this order.', 'orboni-for-learnpress'),
                    $id,
                    $label,
                    self::money($session, 'amount_received')
                );
            } elseif ($now === 'held') {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the order's status, e.g. "Completed", 3: the amount received, with its currency */
                    __('Money arrived on Orboni payment page %1$s of this order, which is %2$s: %3$s, held for your review in the Orboni dashboard. Decide there, and send it back to the student from your wallet if they paid twice.', 'orboni-for-learnpress'),
                    $id,
                    $label,
                    self::money($session, 'amount_received')
                );
            } elseif ($now === 'asks') {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the order's status, e.g. "Failed", 3: the amount received, 4: the amount due, each with its currency */
                    __('Part of a payment arrived on Orboni payment page %1$s of this order, which is %2$s: %3$s of %4$s. The page asks the student for the rest, and a payment in full there completes this order: nothing is to be sent back yet.', 'orboni-for-learnpress'),
                    $id,
                    $label,
                    self::money($session, 'amount_received'),
                    self::money($session, 'amount_due')
                );
            } else {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the order's status, e.g. "Completed", 3: the amount received, 4: the amount due, each with its currency */
                    __('Part of a payment arrived on Orboni payment page %1$s of this order, which is %2$s: %3$s of %4$s. It does not pay this order: send it back to the student from your wallet.', 'orboni-for-learnpress'),
                    $id,
                    $label,
                    self::money($session, 'amount_received'),
                    self::money($session, 'amount_due')
                );
            }
            self::note($order, $text);
            Orboni_LP_Log::error(sprintf('Order %d: money %s on session %s of an order another page paid.', $order_id, $payment, $id));
            if ($now === 'back' || $now === 'held') {
                // Money to settle: on its way is emailed only if it then vanishes ({@see vanished()}) or lands.
                self::alert($order_id, 'elsewhere:'.$id.':'.$now, $text);
            }
        }
        self::set_state($order_id, $session);
    }

    /** "Paid with 25.00 USDT on TRON (25.00 USD) through Orboni, session cs_live_…." @param  array<string, mixed>  $session */
    private static function paid_note(array $session)
    {
        $payment = is_array($session['payment'] ?? null) ? $session['payment'] : [];
        $test = empty($session['livemode']) ? ' '.__('(test payment)', 'orboni-for-learnpress') : '';
        $late = ! empty($session['paid_late']) ? ' '.__('It arrived after the payment page expired.', 'orboni-for-learnpress') : '';

        if (isset($payment['coin'], $payment['amount'])) {
            return sprintf(
                /* translators: 1: coin amount, 2: coin, 3: network, 4: the amount it counted for, with its currency, 5: session id */
                __('Paid with %1$s %2$s on %3$s (%4$s) through Orboni, session %5$s.', 'orboni-for-learnpress'),
                (string) $payment['amount'],
                (string) $payment['coin'],
                self::chain($payment),
                self::money($session, 'amount_received'),
                (string) $session['id']
            ).$test.$late;
        }

        return sprintf(
            /* translators: 1: the amount, with its currency, 2: session id */
            __('Paid %1$s through Orboni, session %2$s.', 'orboni-for-learnpress'),
            self::money($session, 'amount_received'),
            (string) $session['id']
        ).$test.$late;
    }

    /** "TRON", "BNB Chain". @param  array<string, mixed>  $payment */
    private static function chain(array $payment)
    {
        $chain = (string) ($payment['chain'] ?? '');

        return self::CHAIN_NAMES[$chain] ?? ucfirst($chain);
    }

    /**
     * One of the session's decimal amounts with its currency: "25.00 EUR", "1500 JPY".
     *
     * @param  array<string, mixed>  $session
     */
    private static function money(array $session, $field)
    {
        $currency = strtoupper((string) ($session['currency'] ?? 'usd'));

        return number_format((float) ($session[$field] ?? 0), Orboni_LP_Settings::decimals($currency), '.', '').' '.$currency;
    }
}
