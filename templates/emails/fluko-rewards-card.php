<?php

/**
 * The email with the code of a gift card.
 *
 * Override by copying to yourtheme/woocommerce/emails/fluko-rewards-card.php.
 *
 * @version 1.0.0
 *
 * @var string    $code    The code in groups of four.
 * @var string    $amount  What is on the card.
 * @var string    $sender  Who has bought the card, empty when it is for the buyer.
 * @var string    $message A few words from the buyer, may be empty.
 * @var string    $link    Address of the shop.
 * @var string    $email_heading
 * @var string    $additional_content
 * @var \WC_Email $email
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- the hooks are of WooCommerce, the variables are local: the template runs inside a function.

do_action('woocommerce_email_header', $email_heading, $email);
?>
<p>
    <?php
    if ($sender !== '') {
        /* translators: 1: name of a person, 2: sum of money. */
        echo esc_html(sprintf(__('%1$s has sent you a gift card with %2$s on it.', 'fluko-rewards-for-woocommerce'), $sender, $amount));
    } else {
        /* translators: %s: sum of money. */
        echo esc_html(sprintf(__('Here is your gift card with %s on it.', 'fluko-rewards-for-woocommerce'), $amount));
    }
?>
</p>
<?php if ($message !== '') : ?>
    <blockquote style="margin: 0 0 16px; padding: 0 0 0 16px; border-left: 3px solid #cccccc;"><?php echo wp_kses_post(nl2br(esc_html($message))); ?></blockquote>
<?php endif; ?>
<table class="td" cellspacing="0" cellpadding="16" border="1" width="100%" style="margin-bottom: 16px;">
    <tbody>
        <tr>
            <td class="td" style="text-align: center;">
                <?php esc_html_e('Your code', 'fluko-rewards-for-woocommerce'); ?><br>
                <strong style="font-size: 20px; line-height: 1.6; white-space: nowrap;"><?php echo esc_html($code); ?></strong>
            </td>
        </tr>
    </tbody>
</table>
<p><?php esc_html_e('Enter the code in the cart or at checkout. It pays for the products and the delivery, and what is left stays on the card for the next time.', 'fluko-rewards-for-woocommerce'); ?></p>
<p><?php esc_html_e('Keep the code to yourself: anybody who has it can use the card.', 'fluko-rewards-for-woocommerce'); ?></p>
<p><a href="<?php echo esc_url($link); ?>"><?php esc_html_e('Go to the store', 'fluko-rewards-for-woocommerce'); ?></a></p>
<?php
if ($additional_content !== '') {
    echo wp_kses_post(wpautop(wptexturize($additional_content)));
}

do_action('woocommerce_email_footer', $email);
