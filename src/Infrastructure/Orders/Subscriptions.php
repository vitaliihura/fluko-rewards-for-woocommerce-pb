<?php

declare(strict_types=1);

namespace Fluko\Rewards\Infrastructure\Orders;

use Fluko\Rewards\Admin\Settings;
use Fluko\Rewards\Infrastructure\Cart\EarnOffer;
use Fluko\Rewards\Kernel\Hooks;
use Fluko\Rewards\Kernel\Module;

defined('ABSPATH') || exit;

/**
 * WooCommerce Subscriptions copies everything it finds on an order to the
 * subscription and from there to every renewal. What was paid with bonuses
 * or a gift card once must not count as paid again, and a renewal brings
 * bonuses by the rules of its own day.
 */
final class Subscriptions implements Module
{
    private const PREFIX = '_fluko_rewards_';

    public function __construct(
        private readonly Hooks $hooks,
        private readonly EarnOffer $offer,
    ) {}

    public function register(): void
    {
        $this->hooks->filter('wc_subscriptions_object_data', self::withoutMarks(...));
        $this->hooks->filter('wcs_new_order_created', $this->start(...));
    }

    private static function withoutMarks(mixed $data): mixed
    {
        return is_array($data)
            ? array_filter($data, static fn(int|string $key): bool => ! str_starts_with((string) $key, self::PREFIX), ARRAY_FILTER_USE_KEY)
            : $data;
    }

    private function start(mixed $order): mixed
    {
        if (! $order instanceof \WC_Order) {
            return $order;
        }

        foreach ($order->get_items() as $item) {
            if (! $item instanceof \WC_Order_Item_Product) {
                continue;
            }

            // Another plugin may have read the line before its marks were
            // copied: a mark that is not in memory would stay in the database.
            $item->read_meta_data(true);
            $item->delete_meta_data(OrderBonuses::SPEND_META);
            $item->delete_meta_data(OrderBonuses::EARN_META);

            if (Settings::all()['enabled']) {
                $this->offer->writeTo($item, $order);
            }

            $item->save();
        }

        return $order;
    }
}
