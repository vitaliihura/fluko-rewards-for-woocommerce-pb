<?php

declare(strict_types=1);

namespace Fluko\Rewards\Infrastructure\Orders;

use Fluko\Rewards\Domain\Amount;
use Fluko\Rewards\Kernel\Hooks;
use Fluko\Rewards\Kernel\Module;

defined('ABSPATH') || exit;

/**
 * Lets the shop refund an order paid with a gift card in the usual window of
 * WooCommerce.
 *
 * WooCommerce refuses to refund more than the payment method has received.
 * While the shop makes a refund, the order shows its full price instead.
 * Before the refund is saved it is split: money goes back first, so the
 * payment plugin never gets more than it was paid, the rest goes to the card.
 */
final class CardRefunds implements Module
{
    /** The order whose full price is shown now, zero for none. */
    private int $open = 0;

    public function __construct(private readonly Hooks $hooks) {}

    public function register(): void
    {
        $this->hooks->action('wp_ajax_woocommerce_refund_line_items', function (): void {
            // phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce checks it next, nothing is written here.
            if (! $this->begin(isset($_POST['order_id']) ? absint(wp_unslash($_POST['order_id'])) : 0)) {
                // No money is left, so there is nothing to ask the payment method for.
                $_POST['api_refund'] = 'false';
            }
            // phpcs:enable
        }, 1, 0);
        $this->hooks->filter('rest_request_before_callbacks', function (mixed $response, mixed $handler, \WP_REST_Request $request): mixed {
            if ($request->get_method() === 'POST' && preg_match('~^/wc/v\d+/orders/(\d+)/refunds$~', $request->get_route(), $match) === 1 && ! $this->begin((int) $match[1])) {
                $request->set_param('api_refund', false);
            }

            return $response;
        }, 10, 3);
        $this->hooks->filter('rest_request_after_callbacks', function (mixed $response): mixed {
            $this->open = 0;

            return $response;
        });
        $this->hooks->filter('woocommerce_order_get_total', $this->showFullPrice(...), 1000, 2);
        $this->hooks->action('woocommerce_create_refund', $this->split(...));
        $this->hooks->filter('woocommerce_order_is_partially_refunded', $this->isPartial(...), 10, 2);
    }

    /**
     * @return bool False when only the card can get something back.
     */
    public function begin(int $orderId): bool
    {
        $this->open = 0;
        $order = wc_get_order($orderId);

        if (! $order instanceof \WC_Order || OrderCards::refundable($order) === 0) {
            return true;
        }

        $this->open = $orderId;

        return self::money($order) > 0;
    }

    /**
     * Money that can still go back.
     *
     * @param int $new The refund being made. With taxes WooCommerce saves it
     *                 before it is ready, so it counts as made already.
     */
    private static function money(\WC_Order $order, int $new = 0): int
    {
        Refunds::forget($order->get_id());
        $left = Amount::fromDecimal((float) $order->get_total('edit'));

        foreach ($order->get_refunds() as $refund) {
            if ($refund->get_id() !== $new) {
                $left -= Amount::fromDecimal((float) $refund->get_amount());
            }
        }

        return max(0, $left);
    }

    private function showFullPrice(mixed $total, \WC_Order $order): mixed
    {
        return $this->open !== 0 && $order->get_id() === $this->open
            ? wc_format_decimal((float) $total + OrderCards::refundable($order) / Amount::SCALE, wc_get_price_decimals())
            : $total;
    }

    private function split(\WC_Order_Refund $refund): void
    {
        $open = $this->open;
        $this->open = 0;

        if ($open === 0 || $refund->get_parent_id() !== $open) {
            return;
        }

        $order = wc_get_order($open);

        if (! $order instanceof \WC_Order) {
            return;
        }

        $amount = Amount::fromDecimal((float) $refund->get_amount());
        $money = min($amount, self::money($order, $refund->get_id()));

        if ($money < $amount) {
            OrderCards::giveBack($refund, $amount - $money);
            $refund->set_amount((string) ($money / Amount::SCALE));
            $refund->set_total((string) (-$money / Amount::SCALE));
        }
    }

    /**
     * All the money is back but the card still pays for a part: such an
     * order is not refunded yet.
     */
    private function isPartial(mixed $partial, int $orderId): mixed
    {
        Refunds::forget($orderId);
        $order = wc_get_order($orderId);

        return $partial || ($order instanceof \WC_Order && OrderCards::refundable($order) > 0);
    }
}
