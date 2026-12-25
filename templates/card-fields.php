<?php

/**
 * Who gets the gift card, on the page of the product.
 *
 * Override by copying to yourtheme/fluko/rewards/card-fields.php. Keep the
 * names of the fields.
 *
 * @version 1.0.0
 *
 * @var string $to      Typed before, may be empty.
 * @var string $message Typed before, may be empty.
 * @var int    $length  The longest message.
 */

declare(strict_types=1);

defined('ABSPATH') || exit;
?>
<div class="fluko-rewards-card-fields" data-fluko-style="theme">
    <p class="fluko-rewards-card-fields__field">
        <label for="fluko-rewards-to"><?php esc_html_e('Email of the recipient (optional)', 'fluko-rewards-for-woocommerce'); ?></label>
        <input type="email" class="input-text fluko-rewards-spend__input" id="fluko-rewards-to" name="fluko_rewards_to" maxlength="190" autocomplete="off" value="<?php echo esc_attr($to); ?>" aria-describedby="fluko-rewards-to-hint">
        <small id="fluko-rewards-to-hint"><?php esc_html_e('The code goes to this address as soon as the order is paid. Leave it empty to get the code yourself.', 'fluko-rewards-for-woocommerce'); ?></small>
    </p>
    <p class="fluko-rewards-card-fields__field">
        <label for="fluko-rewards-message"><?php esc_html_e('Message (optional)', 'fluko-rewards-for-woocommerce'); ?></label>
        <textarea class="input-text fluko-rewards-spend__input" id="fluko-rewards-message" name="fluko_rewards_message" rows="3" maxlength="<?php echo esc_attr((string) $length); ?>"><?php echo esc_textarea($message); ?></textarea>
    </p>
</div>
