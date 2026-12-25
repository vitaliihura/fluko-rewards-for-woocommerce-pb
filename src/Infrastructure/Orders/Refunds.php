<?php

declare(strict_types=1);

namespace Fluko\Rewards\Infrastructure\Orders;

use Fluko\Rewards\Domain\Amount;
use Fluko\Rewards\Domain\RefundShare;

defined('ABSPATH') || exit;

/**
 * Which part of every order line has been refunded.
 */
final class Refunds
{
    /**
     * @param array<int, array{sum: float, quantity: float}> $lines    What the refunds say about each line.
     * @param float                                          $loose    Refunded without naming lines.
     * @param float                                          $leftover The order without the refunds that name lines.
     */
    private function __construct(
        private readonly array $lines,
        private readonly float $loose,
        private readonly float $leftover,
    ) {}

    public static function of(\WC_Order $order): self
    {
        $loose = 0.0;
        $named = 0.0;
        $lines = [];

        foreach ($order->get_refunds() as $refund) {
            $inLines = 0.0;

            foreach ($refund->get_items(['line_item', 'shipping', 'fee']) as $item) {
                if (! $item instanceof \WC_Order_Item_Product && ! $item instanceof \WC_Order_Item_Shipping && ! $item instanceof \WC_Order_Item_Fee) {
                    continue;
                }

                $sum = abs((float) $item->get_total()) + abs((float) $item->get_total_tax());
                $inLines += $sum;

                if ($item instanceof \WC_Order_Item_Product) {
                    $id = (int) $item->get_meta('_refunded_item_id');
                    $lines[$id] = [
                        'sum' => ($lines[$id]['sum'] ?? 0.0) + $sum,
                        'quantity' => ($lines[$id]['quantity'] ?? 0.0) + abs((float) $item->get_quantity()),
                    ];
                }
            }

            $named += $inLines;
            // A part of the refund may have gone back to a gift card.
            $whole = abs((float) $refund->get_amount()) + OrderCards::back($refund) / Amount::SCALE;
            $loose += max(0.0, round($whole - $inLines, wc_get_price_decimals()));
        }

        return new self($lines, $loose, (float) $order->get_total('edit') + OrderCards::paid($order) / Amount::SCALE - $named);
    }

    /**
     * Another request may have refunded more since the order was read. The
     * names of the caches differ between versions of WooCommerce.
     */
    public static function forget(int $orderId): void
    {
        foreach (['refunds', 'refund_ids', 'total_refunded'] as $key) {
            wp_cache_delete(\WC_Cache_Helper::get_cache_prefix('orders') . $key . $orderId, 'orders');
        }
    }

    /**
     * Only refunds that name the line, from 0 to 1.
     */
    public function named(\WC_Order_Item_Product $item): float
    {
        return RefundShare::line(
            (float) $item->get_total() + (float) $item->get_total_tax(),
            $this->lines[$item->get_id()]['sum'] ?? 0.0,
            (float) $item->get_quantity(),
            $this->lines[$item->get_id()]['quantity'] ?? 0.0,
        );
    }

    /**
     * All refunds, from 0 to 1.
     */
    public function share(\WC_Order_Item_Product $item): float
    {
        return RefundShare::withLoose($this->named($item), $this->loose, $this->leftover);
    }
}
