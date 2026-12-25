<?php

/**
 * The bonus field on the classic cart and checkout pages.
 *
 * Override by copying to yourtheme/fluko/rewards/spend.php. Keep the data
 * attributes: the plugin script looks for them.
 *
 * @version 1.0.0
 *
 * @var string $name    How the shop calls its bonuses.
 * @var string $balance Bonuses on the account.
 * @var string $allowed The most this order can take.
 * @var string $max     The same sum for the input field.
 * @var string $used    Bonuses spent on this order, empty when none.
 * @var string $message The answer to the last action, may be empty.
 */

declare(strict_types=1);

defined('ABSPATH') || exit;
?>
<div class="fluko-rewards-spend" data-fluko-style="theme" data-fluko-rewards-spend>
    <p class="fluko-rewards-spend__title">
        <?php
        /* translators: 1: the name of the bonuses, for example "Bonuses" or "Cashback", 2: number. */
        echo esc_html(sprintf(__('%1$s on your account: %2$s', 'fluko-rewards-for-woocommerce'), $name, $balance));
?>
    </p>
    <?php if ($used !== '') : ?>
        <div class="fluko-rewards-spend__row">
            <span class="fluko-rewards-spend__used">
                <?php
        /* translators: %s: number of bonuses. */
        echo esc_html(sprintf(__('Used on this order: %s', 'fluko-rewards-for-woocommerce'), $used));
        ?>
            </span>
            <button type="button" class="fluko-rewards-spend__remove" data-fluko-rewards-remove><?php esc_html_e('Remove', 'fluko-rewards-for-woocommerce'); ?></button>
        </div>
    <?php else : ?>
        <label class="fluko-rewards-spend__label" for="fluko-rewards-amount">
            <?php
        /* translators: %s: number of bonuses. */
        echo esc_html(sprintf(__('Use up to %s', 'fluko-rewards-for-woocommerce'), $allowed));
        ?>
        </label>
        <div class="fluko-rewards-spend__row">
            <input type="text" inputmode="decimal" autocomplete="off" id="fluko-rewards-amount" class="input-text fluko-rewards-spend__input"
                value="<?php echo esc_attr($max); ?>" data-fluko-rewards-amount>
            <button type="button" class="<?php echo esc_attr(trim('button fluko-rewards-spend__button ' . wc_wp_theme_get_element_class_name('button'))); ?>" data-fluko-rewards-apply><?php esc_html_e('Apply', 'fluko-rewards-for-woocommerce'); ?></button>
        </div>
    <?php endif; ?>
    <p class="fluko-rewards-spend__message" role="status" data-fluko-rewards-message><?php echo esc_html($message); ?></p>
</div>
