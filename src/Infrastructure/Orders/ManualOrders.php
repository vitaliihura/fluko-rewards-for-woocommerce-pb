<?php

declare(strict_types=1);

namespace Fluko\Rewards\Infrastructure\Orders;

use Fluko\Rewards\Admin\Settings;
use Fluko\Rewards\Infrastructure\Cart\EarnOffer;
use Fluko\Rewards\Infrastructure\Ledger\Ledger;
use Fluko\Rewards\Kernel\Hooks;
use Fluko\Rewards\Kernel\Module;

defined('ABSPATH') || exit;

/**
 * An order the shop has typed in by hand, for example by phone, never went
 * through the checkout, so its bonuses are counted here. The shop may still
 * change prices and pieces, that is why they are counted again until the
 * order brings them.
 */
final class ManualOrders implements Module
{
    public function __construct(
        private readonly Hooks $hooks,
        private readonly EarnOffer $offer,
        private readonly Ledger $ledger,
    ) {}

    public function register(): void
    {
        // Before the journal looks at the order.
        $this->hooks->action('woocommerce_order_status_changed', $this->count(...), 5);
        // After WooCommerce has saved the order screen.
        $this->hooks->action('woocommerce_process_shop_order_meta', $this->count(...), 60);
    }

    private function count(int $orderId): void
    {
        $order = wc_get_order($orderId);

        if (
            ! $order instanceof \WC_Order
            || $order->get_created_via() !== 'admin'
            || $order->get_customer_id() === 0
            || ! Settings::all()['enabled']
            || $this->ledger->has($orderId, Ledger::EARN)
        ) {
            return;
        }

        foreach ($order->get_items() as $item) {
            if ($item instanceof \WC_Order_Item_Product) {
                $this->offer->writeTo($item, $order);
                $item->save();
            }
        }
    }
}
