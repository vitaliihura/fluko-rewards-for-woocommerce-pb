<?php

declare(strict_types=1);

namespace Fluko\Rewards\Infrastructure\Cart;

defined('ABSPATH') || exit;

/**
 * The order the customer has placed but could not pay. WooCommerce goes on
 * with it at the next try, so what it holds is still theirs to use. Without
 * this the second try would offer less than the first one.
 */
final class UnpaidOrder
{
    private const KEYS = ['order_awaiting_payment', 'store_api_draft_order'];

    /**
     * @param callable(int): int $held What an order holds.
     */
    public function sum(callable $held): int
    {
        $ids = array_filter(array_unique(array_map(static fn(string $key): int => (int) WC()->session?->get($key, 0), self::KEYS)));
        $sum = 0;

        foreach ($ids as $id) {
            $order = wc_get_order($id);

            if ($order instanceof \WC_Order && $order->has_status(['pending', 'failed', 'checkout-draft'])) {
                $sum += $held($id);
            }
        }

        return $sum;
    }

    /**
     * The cart has changed since then, so WooCommerce has made a new order
     * and the old one keeps what it holds until the shop cancels it.
     */
    public function forget(): void
    {
        WC()->session?->set('order_awaiting_payment', null);
    }
}
