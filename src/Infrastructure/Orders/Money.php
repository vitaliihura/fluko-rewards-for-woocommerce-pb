<?php

declare(strict_types=1);

namespace Fluko\Rewards\Infrastructure\Orders;

use Fluko\Rewards\Domain\Amount;

defined('ABSPATH') || exit;

/**
 * A sum on a card is money, so it is shown with the currency.
 */
final class Money
{
    public static function text(int $units, string $currency = ''): string
    {
        return html_entity_decode(wp_strip_all_tags(wc_price($units / Amount::SCALE, $currency === '' ? [] : ['currency' => $currency])), ENT_QUOTES, 'UTF-8');
    }
}
