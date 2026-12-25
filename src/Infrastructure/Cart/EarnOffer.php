<?php

declare(strict_types=1);

namespace Fluko\Rewards\Infrastructure\Cart;

use Fluko\Rewards\Admin\Settings;
use Fluko\Rewards\Domain\Amount;
use Fluko\Rewards\Infrastructure\Currency;
use Fluko\Rewards\Infrastructure\Orders\OrderBonuses;
use Fluko\Rewards\Infrastructure\Orders\Rules;

defined('ABSPATH') || exit;

/**
 * How many bonuses a purchase brings. The shop pages and the order count
 * with the same code, so the customer gets what the page has promised.
 */
final class EarnOffer
{
    public function __construct(private readonly Rules $rules) {}

    /**
     * One piece at the price of today.
     */
    public function forProduct(\WC_Product $product): int
    {
        if (! Settings::open(get_current_user_id()) || ! Currency::fits() || $product->get_price() === '') {
            return 0;
        }

        $price = self::withTax() ? wc_get_price_including_tax($product) : wc_get_price_excluding_tax($product);

        return $this->rules->bonus($product, Amount::fromDecimal((float) $price), 1.0, get_current_user_id());
    }

    /**
     * What is left to pay for the products counts, after coupons and spent
     * bonuses.
     */
    public function forCart(): int
    {
        if (! Settings::open(get_current_user_id()) || ! Currency::fits()) {
            return 0;
        }

        $sum = 0;

        foreach (WC()->cart?->get_cart() ?? [] as $line) {
            if (($line['data'] ?? null) instanceof \WC_Product) {
                $sum += $this->forLine($line['data'], (float) ($line['line_total'] ?? 0), (float) ($line['line_tax'] ?? 0), (float) $line['quantity'], get_current_user_id());
            }
        }

        return $sum;
    }

    public function forLine(\WC_Product $product, float $total, float $tax, float $quantity, int $userId): int
    {
        return $this->rules->bonus($product, Amount::fromDecimal(self::withTax() ? $total + $tax : $total), $quantity, $userId);
    }

    /**
     * The rule of today is written down: later changes do not touch orders
     * that were already placed.
     */
    public function writeTo(\WC_Order_Item_Product $item, \WC_Order $order): void
    {
        $product = $item->get_product();

        if ($product instanceof \WC_Product) {
            $item->update_meta_data(OrderBonuses::EARN_META, Amount::toDecimal(
                Settings::open($order->get_customer_id()) && Currency::fits($order->get_currency())
                    ? $this->forLine($product, (float) $item->get_total(), (float) $item->get_total_tax(), (float) $item->get_quantity(), $order->get_customer_id())
                    : 0,
            ));
        }
    }

    /**
     * Bonuses follow the prices the customer sees in the cart.
     */
    private static function withTax(): bool
    {
        return get_option('woocommerce_tax_display_cart') === 'incl';
    }
}
