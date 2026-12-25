<?php

/**
 * How many bonuses the order brings, a row in the totals of the classic cart
 * and checkout.
 *
 * Override by copying to yourtheme/fluko/rewards/earn-total.php.
 *
 * @version 1.0.0
 *
 * @var string                                             $label  For example "Bonuses for this order".
 * @var string                                             $amount Number with a plus sign.
 * @var array{text: string, url: string, link: string}|null $hint   For a guest: a note and a link to the account page.
 */

declare(strict_types=1);

defined('ABSPATH') || exit;
?>
<tr class="fluko-rewards-earn-total">
    <th><?php echo esc_html($label); ?></th>
    <td data-title="<?php echo esc_attr($label); ?>">
        <?php echo esc_html($amount); ?>
        <?php if ($hint !== null) : ?>
            <span class="fluko-rewards-earn__hint">
                <?php echo esc_html($hint['text']); ?>
                <?php if ($hint['url'] !== '') : ?>
                    <a href="<?php echo esc_url($hint['url']); ?>"><?php echo esc_html($hint['link']); ?></a>
                <?php endif; ?>
            </span>
        <?php endif; ?>
    </td>
</tr>
