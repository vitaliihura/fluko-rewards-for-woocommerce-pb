<?php

/**
 * Gift cards bought with an order, on the page of the order.
 *
 * Override by copying to yourtheme/fluko/rewards/bought-cards.php.
 *
 * @version 1.0.0
 *
 * @var list<array{code: string, own: bool, to: string, left: string}> $cards The code is whole only on the cards of the buyer.
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- the template runs inside a function, its variables are local.
?>
<section class="fluko-rewards-bought" data-fluko-style="theme">
    <h2><?php esc_html_e('Gift cards', 'fluko-rewards-for-woocommerce'); ?></h2>
    <ul>
        <?php foreach ($cards as $item) : ?>
            <li>
                <strong><?php echo esc_html($item['code']); ?></strong><br>
                <?php
                echo esc_html(
                    $item['own']
                        /* translators: %s: sum of money. */
                        ? sprintf(__('Left on the card: %s', 'fluko-rewards-for-woocommerce'), $item['left'])
                        : ($item['to'] === ''
                            ? __('The code was sent by email', 'fluko-rewards-for-woocommerce')
                            /* translators: %s: email address. */
                            : sprintf(__('The code was sent to %s', 'fluko-rewards-for-woocommerce'), $item['to'])),
                );
            ?>
            </li>
        <?php endforeach; ?>
    </ul>
</section>
