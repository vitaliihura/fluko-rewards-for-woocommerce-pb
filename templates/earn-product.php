<?php

/**
 * How many bonuses the product brings, next to the add to cart button.
 *
 * Override by copying to yourtheme/fluko/rewards/earn-product.php. Keep the
 * data attributes: the plugin script changes the line with the variation.
 *
 * @version 1.0.0
 *
 * @var string                                             $text       The line, empty until a variation is chosen.
 * @var array{text: string, url: string, link: string}|null $hint       For a guest: a note and a link to the account page.
 * @var array<int, string>                                 $variations The line of each variation by its id.
 */

declare(strict_types=1);

defined('ABSPATH') || exit;
?>
<div class="fluko-rewards-earn" data-fluko-style="theme" data-fluko-rewards-earn<?php echo $variations === [] ? '' : ' data-fluko-rewards-variations="' . esc_attr((string) wp_json_encode($variations)) . '"'; ?><?php echo $text === '' ? ' hidden' : ''; ?>>
    <span class="fluko-rewards-earn__text" data-fluko-rewards-earn-text aria-live="polite"><?php echo esc_html($text); ?></span>
    <?php if ($hint !== null) : ?>
        <span class="fluko-rewards-earn__hint">
            <?php echo esc_html($hint['text']); ?>
            <?php if ($hint['url'] !== '') : ?>
                <a href="<?php echo esc_url($hint['url']); ?>"><?php echo esc_html($hint['link']); ?></a>
            <?php endif; ?>
        </span>
    <?php endif; ?>
</div>
