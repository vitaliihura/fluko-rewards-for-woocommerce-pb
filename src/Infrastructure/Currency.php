<?php

declare(strict_types=1);

namespace Fluko\Rewards\Infrastructure;

defined('ABSPATH') || exit;

/**
 * A bonus is worth one unit of the main currency of the shop. Balances hold
 * no currency, so in an order in another one, for example from a currency
 * switcher, the same number would mean different money. Bonuses are neither
 * given nor taken there.
 */
final class Currency
{
    /**
     * @param string $currency Of an order. Empty for what the customer sees now, the block checkout fills the lines before the currency.
     */
    public static function fits(string $currency = ''): bool
    {
        return ($currency !== '' ? $currency : get_woocommerce_currency()) === self::main();
    }

    /**
     * From the settings: a currency switcher changes only what
     * get_woocommerce_currency() says.
     */
    public static function main(): string
    {
        return (string) get_option('woocommerce_currency', 'USD');
    }
}
