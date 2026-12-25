<?php

declare(strict_types=1);

namespace Fluko\Rewards\Infrastructure\Orders;

use Fluko\Rewards\Admin\Settings;
use Fluko\Rewards\Infrastructure\Cart\CartBonuses;
use Fluko\Rewards\Kernel\Hooks;
use Fluko\Rewards\Kernel\Module;

defined('ABSPATH') || exit;

/**
 * Shows spent bonuses in the totals of an order on a line of their own: on
 * the order pages and in e-mails. WooCommerce adds them to "Discount".
 */
final class OrderTotals implements Module
{
    public function __construct(private readonly Hooks $hooks) {}

    public function register(): void
    {
        $this->hooks->filter('woocommerce_get_order_item_totals', $this->separate(...), 10, 3);
    }

    /**
     * @param array<string, array<string, mixed>> $rows
     *
     * @return array<string, array<string, mixed>>
     */
    private function separate(array $rows, \WC_Abstract_Order $order, string $taxDisplay): array
    {
        if (! isset($rows['discount'])) {
            return $rows;
        }

        // The same choice WooCommerce makes for its own line.
        $withoutTax = $taxDisplay === 'excl' && get_option('woocommerce_tax_display_cart') === 'excl';
        $spent = 0.0;

        foreach ($order->get_items('coupon') as $coupon) {
            if ($coupon instanceof \WC_Order_Item_Coupon && $coupon->get_code() === CartBonuses::CODE) {
                $spent += (float) $coupon->get_discount() + ($withoutTax ? 0.0 : (float) $coupon->get_discount_tax());
            }
        }

        if ($spent <= 0) {
            return $rows;
        }

        $price = static fn(float $sum): string => '-' . wc_price($sum, ['currency' => $order->get_currency()]);
        $left = round($order->get_total_discount($withoutTax) - $spent, wc_get_price_decimals());
        $result = [];

        foreach ($rows as $key => $row) {
            if ($key !== 'discount') {
                $result[$key] = $row;

                continue;
            }

            if ($left > 0) {
                $result['discount'] = ['value' => $price($left)] + $row;
            }

            $result['fluko_rewards'] = [
                'type' => 'fluko_rewards',
                'label' => esc_html(Settings::name()) . ':',
                'value' => $price($spent),
            ];
        }

        return $result;
    }
}
