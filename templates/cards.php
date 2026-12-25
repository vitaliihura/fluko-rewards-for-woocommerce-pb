<?php

/**
 * The gift card field on the classic cart and checkout pages.
 *
 * Override by copying to yourtheme/fluko/rewards/cards.php. Keep the data
 * attributes: the plugin script looks for them.
 *
 * @version 1.0.0
 *
 * @var list<array{id: int, label: string, amount: string, left: string}> $cards Cards that pay for this order.
 * @var string $message The answer to the last action, may be empty.
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- the template runs inside a function, its variables are local.
?>
<div class="fluko-rewards-spend fluko-rewards-cards" data-fluko-style="theme" data-fluko-rewards-cards>
    <?php foreach ($cards as $item) : ?>
        <div class="fluko-rewards-spend__row fluko-rewards-cards__card">
            <span class="fluko-rewards-spend__used">
                <?php echo esc_html($item['label'] . ': ' . $item['amount']); ?>
                <?php if ($item['left'] !== '') : ?>
                    <small class="fluko-rewards-cards__left">
                        <?php
                    /* translators: %s: sum of money. */
                    echo esc_html(sprintf(__('Left on the card: %s', 'fluko-rewards-for-woocommerce'), $item['left']));
                    ?>
                    </small>
                <?php endif; ?>
            </span>
            <button type="button" class="fluko-rewards-spend__remove" data-fluko-rewards-drop="<?php echo esc_attr((string) $item['id']); ?>"
                aria-label="<?php echo esc_attr(sprintf(/* translators: %s: name of the card. */ __('Remove: %s', 'fluko-rewards-for-woocommerce'), $item['label'])); ?>"><?php esc_html_e('Remove', 'fluko-rewards-for-woocommerce'); ?></button>
        </div>
    <?php endforeach; ?>
    <details class="fluko-rewards-cards__more" <?php echo $message !== '' && $cards === [] ? 'open' : ''; ?>>
        <summary class="fluko-rewards-cards__summary"><?php echo $cards === [] ? esc_html__('Have a gift card?', 'fluko-rewards-for-woocommerce') : esc_html__('Add another gift card', 'fluko-rewards-for-woocommerce'); ?></summary>
        <label class="fluko-rewards-spend__label" for="fluko-rewards-card"><?php esc_html_e('Code of the card', 'fluko-rewards-for-woocommerce'); ?></label>
        <div class="fluko-rewards-spend__row">
            <input type="text" autocomplete="off" autocapitalize="characters" spellcheck="false" id="fluko-rewards-card" class="input-text fluko-rewards-spend__input" data-fluko-rewards-code>
            <button type="button" class="<?php echo esc_attr(trim('button fluko-rewards-spend__button ' . wc_wp_theme_get_element_class_name('button'))); ?>" data-fluko-rewards-add><?php esc_html_e('Apply', 'fluko-rewards-for-woocommerce'); ?></button>
        </div>
    </details>
    <p class="fluko-rewards-spend__message" role="status"><?php echo esc_html($message); ?></p>
</div>
