<?php

/**
 * The email with the code of a gift card, plain text.
 *
 * Override by copying to yourtheme/woocommerce/emails/plain/fluko-rewards-card.php.
 *
 * @version 1.0.0
 *
 * @var string $code    The code in groups of four.
 * @var string $amount  What is on the card.
 * @var string $sender  Who has bought the card, empty when it is for the buyer.
 * @var string $message A few words from the buyer, may be empty.
 * @var string $link    Address of the shop.
 * @var string $email_heading
 * @var string $additional_content
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- the hooks are of WooCommerce, the variables are local: the template runs inside a function.

echo esc_html(wp_strip_all_tags($email_heading)) . "\n\n";
echo esc_html(
    $sender !== ''
        /* translators: 1: name of a person, 2: sum of money. */
        ? sprintf(__('%1$s has sent you a gift card with %2$s on it.', 'fluko-rewards-for-woocommerce'), $sender, $amount)
        /* translators: %s: sum of money. */
        : sprintf(__('Here is your gift card with %s on it.', 'fluko-rewards-for-woocommerce'), $amount),
) . "\n\n";

if ($message !== '') {
    echo esc_html($message) . "\n\n";
}

echo esc_html__('Your code', 'fluko-rewards-for-woocommerce') . ': ' . esc_html($code) . "\n\n";
echo esc_html__('Enter the code in the cart or at checkout. It pays for the products and the delivery, and what is left stays on the card for the next time.', 'fluko-rewards-for-woocommerce') . "\n\n";
echo esc_html__('Keep the code to yourself: anybody who has it can use the card.', 'fluko-rewards-for-woocommerce') . "\n\n";
echo esc_html__('Go to the store', 'fluko-rewards-for-woocommerce') . ': ' . esc_url($link) . "\n\n";

if ($additional_content !== '') {
    echo esc_html(wp_strip_all_tags(wptexturize($additional_content))) . "\n\n";
}

echo wp_kses_post(apply_filters('woocommerce_email_footer_text', get_option('woocommerce_email_footer_text')));
