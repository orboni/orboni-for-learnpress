<?php

defined('ABSPATH') || exit;

/**
 * The payment method's settings, as LearnPress keeps a payment method's:
 * one option, `learn_press_orboni`, an array saved by LearnPress's own
 * settings screen (LearnPress → Settings → Payments → Crypto (Orboni)).
 * Read here; written by LearnPress, through the fields of
 * {@see Orboni_LP_Gateway::get_settings()} and {@see sanitize()}.
 */
class Orboni_LP_Settings
{
    /** The method's id in LearnPress: its settings section, its orders' `_payment_method`. */
    public const ID = 'orboni';

    /** LearnPress's option for the method's settings. */
    public const OPTION = 'learn_press_orboni';

    /**
     * The currencies Orboni takes a price in, and the decimals of each one's
     * smallest unit (ISO 4217): Orboni turns a price into dollars at the
     * rate of the day, the ECB's or the market's.
     */
    public const CURRENCIES = [
        'USD' => 2, 'EUR' => 2, 'GBP' => 2, 'CHF' => 2, 'PLN' => 2, 'CZK' => 2,
        'HUF' => 2, 'RON' => 2, 'DKK' => 2, 'SEK' => 2, 'NOK' => 2, 'ISK' => 0,
        'TRY' => 2, 'JPY' => 0, 'KRW' => 0, 'CNY' => 2, 'HKD' => 2, 'SGD' => 2,
        'INR' => 2, 'IDR' => 2, 'MYR' => 2, 'PHP' => 2, 'THB' => 2, 'ILS' => 2,
        'AUD' => 2, 'NZD' => 2, 'CAD' => 2, 'MXN' => 2, 'BRL' => 2, 'ZAR' => 2,
        'UAH' => 2, 'ARS' => 2, 'CLP' => 0, 'AED' => 2, 'SAR' => 2, 'TWD' => 2,
        'VND' => 0,
    ];

    /** Orboni's least payment is worth $1: checked here on a dollar site, by Orboni in any other. */
    public const MIN_CENTS = 100;

    public const SECRET_KEY = '/^sk_(live|test)_[A-Za-z0-9]+$/';

    public const WEBHOOK_SECRET = '/^whsec_[A-Za-z0-9]+$/';

    public static function register()
    {
        add_filter('learnpress_metabox_settings_sanitize_option_'.self::OPTION, [self::class, 'sanitize'], 10, 2);
    }

    /**
     * Each field as LearnPress's screen saves it: the keys and the title on
     * one line, the description as plain text.
     *
     * @param  mixed  $value
     * @param  array<string, mixed>  $field
     */
    public static function sanitize($value, $field)
    {
        $id = is_array($field) ? (string) ($field['id'] ?? '') : '';
        if (! is_string($value) || preg_match('/\[(\w+)\]$/', $id, $match) !== 1) {
            return $value;
        }

        return $match[1] === 'description' ? sanitize_textarea_field($value) : sanitize_text_field($value);
    }

    private static function option($field)
    {
        $options = get_option(self::OPTION, []);
        $value = is_array($options) ? ($options[$field] ?? '') : '';

        return is_scalar($value) ? trim((string) $value, " \t\n\r\0\x0B") : '';
    }

    /** The saved secret key, or '' while it is missing or not one. */
    public static function secret_key()
    {
        $key = self::saved_secret_key();

        return preg_match(self::SECRET_KEY, $key) === 1 ? $key : '';
    }

    /** What was saved as the secret key, valid or not: the settings' notices name a wrong one. */
    public static function saved_secret_key()
    {
        return self::option('secret_key');
    }

    public static function webhook_secret()
    {
        $secret = self::saved_webhook_secret();

        return preg_match(self::WEBHOOK_SECRET, $secret) === 1 ? $secret : '';
    }

    public static function saved_webhook_secret()
    {
        return self::option('webhook_secret');
    }

    /** The method's "Debug log" box. */
    public static function debug()
    {
        return self::option('debug') === 'yes';
    }

    /** Its "Enable" box. */
    public static function is_enabled()
    {
        return self::option('enable') === 'yes';
    }

    /** What the student sees at checkout. */
    public static function title()
    {
        $title = self::option('title');

        return $title !== '' ? $title : __('Crypto', 'orboni-for-learnpress');
    }

    public static function description()
    {
        $description = self::option('description');

        return $description !== '' ? $description : __('Pay with USDT, USDC, BTC, ETH or another coin on the next page.', 'orboni-for-learnpress');
    }

    public static function is_test_key()
    {
        return strpos(self::secret_key(), 'sk_test_') === 0;
    }

    /** The site's currency, as LearnPress prices its courses. */
    public static function currency()
    {
        return strtoupper((string) learn_press_get_currency());
    }

    /** Ready to take a payment: a secret key, and a currency Orboni takes. Crypto is offered at checkout only then. */
    public static function is_configured()
    {
        return self::secret_key() !== '' && self::supports_currency(self::currency());
    }

    public static function supports_currency($currency)
    {
        return isset(self::CURRENCIES[strtoupper((string) $currency)]);
    }

    public static function decimals($currency)
    {
        return self::CURRENCIES[strtoupper((string) $currency)] ?? 2;
    }

    /** A price in the currency's smallest unit, as Orboni takes it: 1250 for 12.50 EUR, 1500 for 1500 JPY. */
    public static function minor($amount, $currency)
    {
        return (int) round(((float) $amount) * (10 ** self::decimals($currency)));
    }

    /** "12.50 EUR" for 1250 euro cents, "1500 JPY" for 1500 yen. */
    public static function format_minor($amount, $currency)
    {
        $decimals = self::decimals($currency);

        return number_format(((int) $amount) / (10 ** $decimals), $decimals, '.', '').' '.strtoupper((string) $currency);
    }

    /**
     * This site among others on the same Orboni project: in the idempotency
     * key and the session's metadata, so two sites' order 42 never meet.
     * The home address as saved, not `home_url()`, which a language plugin
     * (WPML's or Polylang's language folders) or a request over https
     * changes from one request to the next: a page made in the student's
     * request would read as another site's in the webhook's.
     */
    public static function site_key()
    {
        return substr(hash('sha256', untrailingslashit((string) get_option('home'))), 0, 12);
    }

    /**
     * The marker 1.0.3 and before put on their pages: a hash of `home_url()`
     * as this request has it. Still taken as this site's, so a page open, or
     * with money on its way, when the plugin was updated is never left
     * behind.
     */
    public static function legacy_site_key()
    {
        return substr(hash('sha256', (string) home_url()), 0, 12);
    }

    /** Whether a session's site marker is this site's: the one made now, or the one before 1.0.4. @param  mixed  $marker */
    public static function is_site($marker)
    {
        $marker = is_string($marker) ? $marker : '';

        return $marker !== '' && ($marker === self::site_key() || $marker === self::legacy_site_key());
    }

    /** The method's settings screen. */
    public static function settings_url()
    {
        return admin_url('admin.php?page=learn-press-settings&tab=payments&section='.self::ID);
    }
}
