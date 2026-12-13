<?php

defined('ABSPATH') || exit;

/**
 * The order's notes on LearnPress's order screen. LearnPress keeps an
 * order's notes (`LP_Order::add_note()`, comments of the type
 * `lp_order_note`) but its order screen (4.4.0 to 4.5.1) shows none of
 * them, so what this plugin notes on an order (paid, part paid, held for
 * review, money that left the chain, a paid order set back…) could be read
 * only under Comments. A box below the order's details lists them, newest
 * first, read-only.
 *
 * Only on an order this plugin has touched: one whose payment method is
 * Crypto, or that has an Orboni payment page (LearnPress 4.4.0's checkout
 * takes up the same order when the student goes back and picks another
 * method, and LearnPress 4.5's REST checkout an order awaiting payment).
 * Every note of the order is listed, LearnPress's own and another plugin's
 * too: they are the order's history, and the box is the one place on the
 * order they can be read.
 */
class Orboni_LP_Admin
{
    /** The box's id on the order's screen. */
    public const BOX = 'orboni-learnpress-notes';

    /** LearnPress's comment type for an order's notes. */
    public const NOTE_TYPE = 'lp_order_note';

    public static function register()
    {
        add_action('add_meta_boxes_'.LP_ORDER_CPT, [self::class, 'add_box']);
    }

    /**
     * Below LearnPress's own Order Details, in the wide column: the notes
     * are sentences, often long, which the side column would draw ten lines
     * high each.
     *
     * @param  WP_Post  $post
     */
    public static function add_box($post)
    {
        if (! $post instanceof WP_Post || ! current_user_can('edit_post', $post->ID) || ! self::staff() || ! self::touched($post->ID)) {
            return;
        }

        add_meta_box(self::BOX, __('Crypto payment (Orboni)', 'orboni-for-learnpress'), [self::class, 'box'], $post->post_type, 'normal', 'high');
    }

    /**
     * Whether the user may edit others' orders: the site's staff. From
     * LearnPress 4.4.2 an instructor may edit orders, an order's author is
     * its buyer, so an instructor who bought a course can open their own
     * order; the notes are written for the site's admins (page ids, money
     * held for review), never for the buyer.
     */
    public static function staff()
    {
        $type = get_post_type_object(LP_ORDER_CPT);

        return $type !== null && isset($type->cap->edit_others_posts) && current_user_can($type->cap->edit_others_posts);
    }

    /** Whether the order is this plugin's: paid with Crypto, or given an Orboni payment page. */
    public static function touched($order_id)
    {
        return (string) Orboni_LP_Orders::meta($order_id, '_payment_method') === Orboni_LP_Settings::ID
            || Orboni_LP_Orders::sessions($order_id) !== []
            || (string) Orboni_LP_Orders::meta($order_id, Orboni_LP_Orders::META_SESSION) !== '';
    }

    /** @return list<WP_Comment> the order's notes, newest first */
    public static function notes($order_id)
    {
        $notes = get_comments([
            'post_id' => (int) $order_id,
            'type' => self::NOTE_TYPE,
            'orderby' => ['comment_date_gmt' => 'DESC', 'comment_ID' => 'DESC'],
            'update_comment_meta_cache' => false,
            'no_found_rows' => true,
        ]);

        return is_array($notes) ? array_values(array_filter($notes, static function ($note) {
            return $note instanceof WP_Comment;
        })) : [];
    }

    /**
     * The notes as text, each with its date and time in the site's own
     * time zone and formats.
     *
     * @param  WP_Post  $post
     */
    public static function box($post)
    {
        $notes = self::notes($post->ID);
        if ($notes === []) {
            echo '<p>'.esc_html__('No notes on this order yet.', 'orboni-for-learnpress').'</p>';

            return;
        }

        echo '<p class="description">'.esc_html__('What happened to this order, newest first.', 'orboni-for-learnpress').'</p>';
        echo '<ol class="orboni-learnpress-notes" style="list-style:none;margin:12px 0 0;padding:0">';
        foreach ($notes as $note) {
            // A note written without its time in UTC (another plugin's, straight into the table): its local time, as saved.
            $time = $note->comment_date_gmt !== '0000-00-00 00:00:00' ? strtotime($note->comment_date_gmt.' UTC') : (int) mysql2date('U', $note->comment_date);
            echo '<li style="margin:0 0 10px;padding:0 0 10px;border-bottom:1px solid #f0f0f1">';
            echo '<p style="margin:0 0 4px;white-space:pre-line">'.esc_html($note->comment_content).'</p>';
            if ($time !== false && $time > 0) {
                echo '<p class="description" style="margin:0"><time datetime="'.esc_attr(gmdate('c', $time)).'">'.esc_html(sprintf(
                    /* translators: 1: a date, 2: a time, in the site's formats */
                    __('%1$s at %2$s', 'orboni-for-learnpress'),
                    wp_date((string) get_option('date_format'), $time),
                    wp_date((string) get_option('time_format'), $time)
                )).'</time></p>';
            }
            echo '</li>';
        }
        echo '</ol>';
    }
}
