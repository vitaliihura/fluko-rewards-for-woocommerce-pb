<?php

declare(strict_types=1);

namespace Fluko\Rewards\Admin;

defined('ABSPATH') || exit;

/**
 * Links under a long table.
 */
final class Pager
{
    /**
     * @param callable(int): string $url Address of a page by its number.
     */
    public static function render(int $page, int $perPage, int $total, callable $url, string $previous, string $next): void
    {
        $pages = (int) ceil($total / $perPage);

        if ($pages < 2) {
            return;
        }

        $first = ($page - 1) * $perPage + 1;
        ?>
        <nav class="fluko-pager" aria-label="<?php esc_attr_e('Pages', 'fluko-rewards-for-woocommerce'); ?>">
            <span>
                <?php
                /* translators: 1: first row on the page, 2: last row on the page, 3: number of rows. */
                echo esc_html(sprintf(__('%1$d to %2$d of %3$s', 'fluko-rewards-for-woocommerce'), $first, min($total, $first + $perPage - 1), number_format_i18n($total)));
        ?>
            </span>
            <span class="fluko-pager__links">
                <?php if ($page > 1) : ?>
                    <a class="fluko-btn fluko-btn--line fluko-btn--sm" href="<?php echo esc_url($url($page - 1)); ?>" rel="prev"><?php echo esc_html($previous); ?></a>
                <?php endif; ?>
                <?php if ($page < $pages) : ?>
                    <a class="fluko-btn fluko-btn--line fluko-btn--sm" href="<?php echo esc_url($url($page + 1)); ?>" rel="next"><?php echo esc_html($next); ?></a>
                <?php endif; ?>
            </span>
        </nav>
        <?php
    }
}
