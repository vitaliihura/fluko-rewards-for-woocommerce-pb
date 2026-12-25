<?php

/**
 * The bonus section in "My account".
 *
 * Override by copying to yourtheme/fluko/rewards/account.php.
 *
 * @version 1.0.0
 *
 * @var string $balance  Number, may be below zero.
 * @var bool   $negative Whether it is below zero.
 * @var string $worth    What the balance can pay for.
 * @var string $term     How long a new sum can be used, may be empty.
 * @var list<string> $upcoming What has to be used in time, soonest first.
 * @var string $review   What a review brings, may be empty.
 * @var list<array{number: string, url: string, amount: string, when: string}> $pending Orders that will bring bonuses.
 * @var list<array{date: string, text: string, url: string, amount: string}>   $history Changes of the balance, newest first.
 * @var string $previous Address of the newer changes, may be empty.
 * @var string $next     Address of the older changes, may be empty.
 * @var string $shop     Address of the shop page.
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- the template runs inside a function, its variables are local.

$button = trim('button ' . wc_wp_theme_get_element_class_name('button'));
?>
<div class="fluko-rewards-account" data-fluko-style="theme">
    <p class="fluko-rewards-account__balance">
        <span><?php esc_html_e('Balance', 'fluko-rewards-for-woocommerce'); ?></span>
        <strong><?php echo esc_html($balance); ?></strong>
    </p>
    <?php if ($negative) : ?>
        <p><?php esc_html_e('The balance goes below zero when something is taken back after it has already been used, for example when a product is returned. You do not have to pay anything: the next purchases will cover it.', 'fluko-rewards-for-woocommerce'); ?></p>
    <?php else : ?>
        <p><?php echo esc_html($worth); ?></p>
    <?php endif; ?>
    <?php if ($upcoming !== []) : ?>
        <ul>
            <?php foreach ($upcoming as $line) : ?>
                <li><?php echo esc_html($line); ?></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <?php if ($term !== '') : ?>
        <p><?php echo esc_html($term); ?></p>
    <?php endif; ?>
    <?php if ($review !== '') : ?>
        <p><?php echo esc_html($review); ?></p>
    <?php endif; ?>

    <?php if ($pending !== []) : ?>
        <h2 class="fluko-rewards-account__title"><?php esc_html_e('On the way', 'fluko-rewards-for-woocommerce'); ?></h2>
        <table class="shop_table shop_table_responsive fluko-rewards-account__table">
            <thead>
                <tr>
                    <th scope="col"><?php esc_html_e('Order', 'fluko-rewards-for-woocommerce'); ?></th>
                    <th scope="col"><?php esc_html_e('Available', 'fluko-rewards-for-woocommerce'); ?></th>
                    <th scope="col"><?php esc_html_e('Amount', 'fluko-rewards-for-woocommerce'); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($pending as $row) : ?>
                    <tr>
                        <td data-title="<?php esc_attr_e('Order', 'fluko-rewards-for-woocommerce'); ?>"><a href="<?php echo esc_url($row['url']); ?>">#<?php echo esc_html($row['number']); ?></a></td>
                        <td data-title="<?php esc_attr_e('Available', 'fluko-rewards-for-woocommerce'); ?>"><?php echo esc_html($row['when']); ?></td>
                        <td data-title="<?php esc_attr_e('Amount', 'fluko-rewards-for-woocommerce'); ?>"><?php echo esc_html($row['amount']); ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>

    <?php if ($history !== []) : ?>
        <h2 class="fluko-rewards-account__title"><?php esc_html_e('History', 'fluko-rewards-for-woocommerce'); ?></h2>
        <table class="shop_table shop_table_responsive fluko-rewards-account__table">
            <thead>
                <tr>
                    <th scope="col"><?php esc_html_e('Date', 'fluko-rewards-for-woocommerce'); ?></th>
                    <th scope="col"><?php esc_html_e('Reason', 'fluko-rewards-for-woocommerce'); ?></th>
                    <th scope="col"><?php esc_html_e('Amount', 'fluko-rewards-for-woocommerce'); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($history as $row) : ?>
                    <tr>
                        <td data-title="<?php esc_attr_e('Date', 'fluko-rewards-for-woocommerce'); ?>"><?php echo esc_html($row['date']); ?></td>
                        <td data-title="<?php esc_attr_e('Reason', 'fluko-rewards-for-woocommerce'); ?>">
                            <?php if ($row['url'] !== '') : ?>
                                <a href="<?php echo esc_url($row['url']); ?>"><?php echo esc_html($row['text']); ?></a>
                            <?php else : ?>
                                <?php echo esc_html($row['text']); ?>
                            <?php endif; ?>
                        </td>
                        <td data-title="<?php esc_attr_e('Amount', 'fluko-rewards-for-woocommerce'); ?>"><?php echo esc_html($row['amount']); ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php if ($previous !== '' || $next !== '') : ?>
            <div class="woocommerce-pagination woocommerce-Pagination fluko-rewards-account__pages">
                <?php if ($previous !== '') : ?>
                    <a class="<?php echo esc_attr($button); ?>" href="<?php echo esc_url($previous); ?>"><?php esc_html_e('Newer', 'fluko-rewards-for-woocommerce'); ?></a>
                <?php endif; ?>
                <?php if ($next !== '') : ?>
                    <a class="<?php echo esc_attr($button); ?>" href="<?php echo esc_url($next); ?>"><?php esc_html_e('Older', 'fluko-rewards-for-woocommerce'); ?></a>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    <?php elseif ($pending === []) : ?>
        <p><?php esc_html_e('Nothing here yet. Your purchases will show up in this list.', 'fluko-rewards-for-woocommerce'); ?></p>
        <p><a class="<?php echo esc_attr($button); ?>" href="<?php echo esc_url($shop); ?>"><?php esc_html_e('Browse products', 'fluko-rewards-for-woocommerce'); ?></a></p>
    <?php endif; ?>
</div>
