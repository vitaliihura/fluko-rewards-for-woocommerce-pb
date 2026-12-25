<?php

/**
 * Emails about the account of a customer, plain text.
 *
 * Override by copying to yourtheme/woocommerce/emails/plain/fluko-rewards.php.
 *
 * @version 1.0.0
 *
 * @var string       $customer First name, may be empty.
 * @var list<string> $lines    What has happened.
 * @var list<array{amount: string, date: string}> $dates Sums with the last day to use them, may be empty.
 * @var string       $link     Address of the account section.
 * @var string       $email_heading
 * @var string       $additional_content
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- the hooks are of WooCommerce, the variables are local: the template runs inside a function.

echo esc_html(wp_strip_all_tags($email_heading)) . "\n\n";
/* translators: %s: customer first name. */
echo ($customer !== '' ? sprintf(esc_html__('Hi %s,', 'fluko-rewards-for-woocommerce'), esc_html($customer)) : esc_html__('Hi,', 'fluko-rewards-for-woocommerce')) . "\n\n";

foreach ($lines as $number => $line) {
    echo esc_html($line) . "\n\n";

    if ($number === 0 && $dates !== []) {
        foreach ($dates as $part) {
            echo '- ' . esc_html($part['amount']) . ', ' . esc_html__('Last day', 'fluko-rewards-for-woocommerce') . ': ' . esc_html($part['date']) . "\n";
        }

        echo "\n";
    }
}

echo esc_html__('See the history in your account', 'fluko-rewards-for-woocommerce') . ': ' . esc_url($link) . "\n\n";

if ($additional_content !== '') {
    echo esc_html(wp_strip_all_tags(wptexturize($additional_content))) . "\n\n";
}

echo wp_kses_post(apply_filters('woocommerce_email_footer_text', get_option('woocommerce_email_footer_text')));
