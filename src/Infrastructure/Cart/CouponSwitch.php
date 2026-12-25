<?php

declare(strict_types=1);

namespace Fluko\Rewards\Infrastructure\Cart;

use Fluko\Rewards\Kernel\Hooks;
use Fluko\Rewards\Kernel\Module;

defined('ABSPATH') || exit;

/**
 * Lets bonuses work in a shop that has coupons turned off.
 *
 * WooCommerce rejects every coupon there, the one of the plugin included.
 * Coupons count as turned on only while WooCommerce checks the cart, so the
 * coupon field stays hidden and codes still cannot be entered.
 */
final class CouponSwitch implements Module
{
    /** @var array<string, bool> Checks that are running now. */
    private array $running = [];

    public function __construct(
        private readonly Hooks $hooks,
        private readonly CartBonuses $cart,
    ) {}

    public function register(): void
    {
        $this->hooks->filter('woocommerce_coupons_enabled', $this->enabled(...));
        $this->hooks->action('woocommerce_before_calculate_totals', fn() => $this->running['totals'] = true, 0);
        $this->hooks->action('woocommerce_after_calculate_totals', fn() => $this->running['totals'] = false, PHP_INT_MAX);
        // WooCommerce looks at the coupons at priority 1.
        $this->hooks->action('woocommerce_check_cart_items', fn() => $this->running['items'] = true, 0);
        $this->hooks->action('woocommerce_check_cart_items', fn() => $this->running['items'] = false, 2);
        $this->hooks->filter('rest_request_before_callbacks', function (mixed $response, mixed $handler, \WP_REST_Request $request): mixed {
            // Everything but adding a coupon; the bonuses can be removed as one.
            $this->running['store'] = str_starts_with($request->get_route(), '/wc/store/')
                && preg_match('~/(apply-coupon|coupons)~', $request->get_route()) !== 1;

            return $response;
        }, 10, 3);
        $this->hooks->filter('rest_request_after_callbacks', function (mixed $response): mixed {
            $this->running['store'] = false;

            return $response;
        });
    }

    private function enabled(mixed $enabled): mixed
    {
        return in_array(true, $this->running, true) && $this->cart->wanted() > 0 ? true : $enabled;
    }
}
