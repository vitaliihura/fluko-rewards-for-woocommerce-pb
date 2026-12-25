<?php

/**
 * Emails about the account of a customer: bonuses added and bonuses that
 * expire soon.
 *
 * Override by copying to yourtheme/woocommerce/emails/fluko-rewards.php.
 *
 * @version 1.0.0
 *
 * @var string       $customer First name, may be empty.
 * @var list<string> $lines    What has happened.
 * @var list<array{amount: string, date: string}> $dates Sums with the last day to use them, may be empty.
 * @var string       $link     Address of the account section.
 * @var string       $email_heading
 * @var string       $additional_content
 * @var bool         $sent_to_admin
 * @var bool         $plain_text
 * @var \WC_Email    $email
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- the hooks are of WooCommerce, the variables are local: the template runs inside a function.

do_action('woocommerce_email_header', $email_heading, $email);
?>
<p>
    <?php
    if ($customer !== '') {
        /* translators: %s: customer first name. */
        printf(esc_html__('Hi %s,', 'fluko-rewards-for-woocommerce'), esc_html($customer));
    } else {
        esc_html_e('Hi,', 'fluko-rewards-for-woocommerce');
    }
?>
</p>
<?php foreach ($lines as $number => $line) : ?>
    <p><?php echo esc_html($line); ?></p>
    <?php if ($number === 0 && $dates !== []) : ?>
        <table class="td" cellspacing="0" cellpadding="6" border="1" width="100%" style="margin-bottom: 16px;">
            <thead>
                <tr>
                    <th class="td" scope="col" style="text-align: start;"><?php esc_html_e('Amount', 'fluko-rewards-for-woocommerce'); ?></th>
                    <th class="td" scope="col" style="text-align: start;"><?php esc_html_e('Last day', 'fluko-rewards-for-woocommerce'); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($dates as $part) : ?>
                    <tr>
                        <td class="td" style="text-align: start;"><?php echo esc_html($part['amount']); ?></td>
                        <td class="td" style="text-align: start;"><?php echo esc_html($part['date']); ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
<?php endforeach; ?>
<p><a href="<?php echo esc_url($link); ?>"><?php esc_html_e('See the history in your account', 'fluko-rewards-for-woocommerce'); ?></a></p>
<?php
if ($additional_content !== '') {
    echo wp_kses_post(wpautop(wptexturize($additional_content)));
}

do_action('woocommerce_email_footer', $email);
