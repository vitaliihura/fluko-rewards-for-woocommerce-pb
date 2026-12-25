<?php

declare(strict_types=1);

namespace Fluko\Rewards\Infrastructure\Cart;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Fluko\Rewards\Admin\Settings;
use Fluko\Rewards\Domain\Amount;
use Fluko\Rewards\Domain\NotEnoughBonuses;
use Fluko\Rewards\Domain\NotEnoughOnCard;
use Fluko\Rewards\Infrastructure\Cards\CardPayment;
use Fluko\Rewards\Infrastructure\Orders\OrderBonuses;
use Fluko\Rewards\Infrastructure\Orders\OrderCards;
use Fluko\Rewards\Kernel\Hooks;
use Fluko\Rewards\Kernel\Log\Logger;
use Fluko\Rewards\Kernel\Module;

defined('ABSPATH') || exit;

/**
 * Carries the bonuses and the gift cards from the cart into the order. The classic and the
 * block checkout build order lines with the same WooCommerce code.
 */
final class CheckoutBonuses implements Module
{
    public function __construct(
        private readonly Hooks $hooks,
        private readonly CartBonuses $cart,
        private readonly OrderBonuses $orders,
        private readonly CardPayment $cards,
        private readonly OrderCards $orderCards,
        private readonly UnpaidOrder $unpaid,
        private readonly EarnOffer $offer,
        private readonly Logger $logger,
    ) {}

    public function register(): void
    {
        $this->hooks->action('woocommerce_checkout_create_order_line_item', $this->fillLine(...), 10, 4);
        // The classic checkout copies the total of the cart, the block one adds
        // the order up again.
        $this->hooks->action('woocommerce_checkout_create_order', fn(\WC_Order $order) => OrderCards::write($order, $this->cards->parts()), 1000);
        $this->hooks->action('woocommerce_store_api_checkout_update_order_meta', function (\WC_Order $order): void {
            OrderCards::apply($order, $this->cards->parts());
            $order->save();
        }, 1000);
        // Not wrapped in the error guard: the exception is what stops the checkout.
        add_action('woocommerce_checkout_order_processed', function (int $orderId, mixed $data, \WC_Order $order): void {
            $this->takeOrRefuse($order, static fn(string $message): \Exception => new \Exception($message));
        }, 10, 3);
        add_action('woocommerce_store_api_checkout_order_processed', function (\WC_Order $order): void {
            $this->takeOrRefuse($order, static fn(string $message): \Exception => new RouteException('fluko_rewards_not_enough', $message, 409));
        });
    }

    private function fillLine(\WC_Order_Item_Product $item, string $cartItemKey, mixed $values, \WC_Order $order): void
    {
        // A subscription is made of the same lines, but nothing is paid with it.
        if (! Settings::all()['enabled'] || $order->get_type() !== 'shop_order') {
            return;
        }

        $this->offer->writeTo($item, $order);
        $item->update_meta_data(OrderBonuses::SPEND_META, Amount::toDecimal($this->cart->usedOnLine($cartItemKey)));
    }

    /**
     * @param callable(string): \Exception $refusal
     */
    private function takeOrRefuse(\WC_Order $order, callable $refusal): void
    {
        try {
            $this->orderCards->take($order);
            $this->orders->take($order);
        } catch (\Throwable $error) {
            $message = __('The sum from your account has already gone to another order. The total has been updated, please check it and try again.', 'fluko-rewards-for-woocommerce');

            if ($error instanceof NotEnoughOnCard) {
                $message = __('The money on your gift card has already gone to another order. The total has been updated, please check it and try again.', 'fluko-rewards-for-woocommerce');
            } elseif (! $error instanceof NotEnoughBonuses) {
                $this->logger->error('Could not take the bonuses or the gift card of an order.', ['order' => $order->get_id(), 'exception' => $error]);
                $message = __('Your bonuses or gift card could not be used right now. Please try again.', 'fluko-rewards-for-woocommerce');
            }

            // The unpaid order stays in the shop and could still be paid from
            // the account page, so it must not keep a discount nobody covered.
            $this->orderCards->drop($order);

            foreach ($order->get_items('coupon') as $coupon) {
                if ($coupon instanceof \WC_Order_Item_Coupon && $coupon->get_code() === CartBonuses::CODE) {
                    $order->remove_coupon($coupon->get_code());
                }
            }

            foreach ($order->get_items() as $item) {
                if ($item instanceof \WC_Order_Item_Product) {
                    $this->offer->writeTo($item, $order);
                    $item->delete_meta_data(OrderBonuses::SPEND_META);
                    $item->save();
                }
            }

            $this->unpaid->forget();
            $this->cards->refresh();

            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a fixed text, WooCommerce escapes it on output.
            throw $refusal($message);
        }
    }
}
