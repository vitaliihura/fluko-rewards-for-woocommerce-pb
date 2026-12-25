<?php

declare(strict_types=1);

namespace Fluko\Rewards\Infrastructure\Cart;

use Fluko\Rewards\Admin\Settings;
use Fluko\Rewards\Domain\Amount;
use Fluko\Rewards\Domain\Portions;
use Fluko\Rewards\Extension\PublicHooks;
use Fluko\Rewards\Infrastructure\Cards\CardProduct;
use Fluko\Rewards\Infrastructure\Currency;
use Fluko\Rewards\Infrastructure\Ledger\Ledger;
use Fluko\Rewards\Kernel\Hooks;
use Fluko\Rewards\Kernel\Module;

defined('ABSPATH') || exit;

/**
 * Spends bonuses in the cart.
 *
 * The discount is a coupon that exists only in memory, so taxes, e-mails,
 * order screens and payment gateways treat it like any other discount. The
 * type is an own one: a fixed WooCommerce coupon takes the same sum from
 * every piece, while bonuses are shared by price and a refund of cheap socks
 * must not bring back half of what was spent on a jacket.
 */
final class CartBonuses implements Module
{
    public const CODE = 'fluko-rewards';
    public const TYPE = 'fluko_rewards';

    private const SESSION = 'fluko_rewards_wanted';

    /** @var array<array-key, int> Units taken from each cart line at the last count. */
    private array $lines = [];

    /** The most the current cart may take, without the wish of the customer. */
    private int $allowed = 0;

    /**
     * Carts being counted now, the inner one last. Another plugin may count a
     * copy, for example for the next payments of a subscription, and a coupon
     * removed from the copy makes WooCommerce count the real cart in between.
     *
     * @var list<mixed>
     */
    private array $counting = [];

    /** @var \WeakMap<\WC_Coupon, true> Coupons that belong to an order, not to the cart. */
    private \WeakMap $ofOrders;

    public function __construct(
        private readonly Hooks $hooks,
        private readonly Ledger $ledger,
        private readonly UnpaidOrder $unpaid,
    ) {
        $this->ofOrders = new \WeakMap();
    }

    public function register(): void
    {
        $this->hooks->filter('woocommerce_coupon_discount_types', $this->addType(...));
        $this->hooks->filter('woocommerce_cart_coupon_types', static fn(array $types): array => [...$types, self::TYPE]);
        $this->hooks->filter('woocommerce_get_shop_coupon_data', $this->couponData(...), 10, 2);
        $this->hooks->filter('woocommerce_coupon_sort', $this->sortLast(...), 10, 2);
        $this->hooks->filter('woocommerce_coupon_get_discount_amount', $this->offerWholePrice(...), 10, 5);
        $this->hooks->filter('woocommerce_coupon_custom_discounts_array', $this->share(...), 10, 2);
        $this->hooks->filter('woocommerce_order_recalculate_coupons_coupon_object', $this->markOrderCoupon(...));
        $this->hooks->filter('woocommerce_cart_totals_coupon_label', $this->label(...), 10, 2);
        $this->hooks->action('woocommerce_before_calculate_totals', $this->prepare(...));
        $this->hooks->action('woocommerce_after_calculate_totals', function (mixed $cart): void {
            while ($this->counting !== [] && array_pop($this->counting) !== $cart) {
                continue;
            }
        });
        $this->hooks->action('woocommerce_removed_coupon', $this->forget(...));
        $this->hooks->action('woocommerce_cart_emptied', fn() => $this->want(0));
    }

    /**
     * Remembers how many bonuses the customer wants to spend. The cart takes
     * less when the balance or the limit is lower.
     */
    public function want(int $units): void
    {
        WC()->session?->set(self::SESSION, $units > 0 ? $units : null);
        $cart = WC()->cart;

        if ($cart === null) {
            return;
        }

        $codes = array_values(array_diff($cart->get_applied_coupons(), [self::CODE]));

        if ($units > 0) {
            $codes[] = self::CODE;
        }

        // Not apply_coupon(): it refuses when the shop has coupons turned off.
        $cart->set_applied_coupons($codes);
    }

    public function wanted(): int
    {
        return (int) WC()->session?->get(self::SESSION, 0);
    }

    public function used(): int
    {
        $this->count();

        return array_sum($this->lines);
    }

    /**
     * The most this cart may take.
     */
    public function allowed(): int
    {
        if ($this->wanted() > 0) {
            $this->count();

            return $this->allowed;
        }

        $sum = 0.0;

        foreach (WC()->cart?->get_cart() ?? [] as $line) {
            if (! CardProduct::is($line['data'] ?? null)) {
                $sum += (float) ($line['line_total'] ?? 0) + (wc_prices_include_tax() ? (float) ($line['line_tax'] ?? 0) : 0.0);
            }
        }

        return $this->cap(Amount::fromDecimal($sum));
    }

    /**
     * What the customer can use now, together with what their unpaid order
     * holds.
     */
    public function balance(): int
    {
        $userId = get_current_user_id();

        return $this->ledger->balance($userId) + $this->unpaid->sum(
            fn(int $orderId): int => $this->ledger->orderUser($orderId) === $userId ? -$this->ledger->orderTotal($orderId, Ledger::SPEND) : 0,
        );
    }

    /**
     * The totals may come from the session without being counted.
     */
    private function count(): void
    {
        if ($this->wanted() > 0 && $this->lines === []) {
            WC()->cart?->calculate_totals();
        }
    }

    private function cap(int $products): int
    {
        if (! Currency::fits()) {
            return 0;
        }

        $decimals = wc_get_price_decimals();
        $limit = PublicHooks::filter(
            PublicHooks::SPEND_LIMIT,
            (float) (Amount::floor($products * (float) Settings::all()['limit'] / 100, $decimals) / Amount::SCALE),
            PublicHooks::notNegative(...),
            (float) ($products / Amount::SCALE),
            get_current_user_id(),
        );

        return min(
            // Cut to the products first: a huge number does not fit an integer.
            Amount::floor(Amount::fromDecimal(min($limit, $products / Amount::SCALE)), $decimals),
            Amount::floor(max(0, $this->balance()), $decimals),
        );
    }

    public function usedOnLine(string $cartItemKey): int
    {
        return $this->lines[$cartItemKey] ?? 0;
    }

    private function prepare(mixed $cart): void
    {
        $this->counting[] = $cart;

        if ($cart !== WC()->cart) {
            return;
        }

        $this->lines = [];

        if ($this->wanted() > 0 && ! $this->canSpend()) {
            $this->want(0);
        }
    }

    private function canSpend(): bool
    {
        return get_current_user_id() > 0 && Settings::open(get_current_user_id()) && Currency::fits() && $this->balance() > 0;
    }

    private function forget(string $code): void
    {
        // A copy of the cart may drop the coupon while the customer keeps it.
        if ($code === self::CODE && ! in_array(self::CODE, WC()->cart?->get_applied_coupons() ?? [], true)) {
            $this->want(0);
        }
    }

    /**
     * @param array<string, string> $types
     *
     * @return array<string, string>
     */
    private function addType(array $types): array
    {
        // The coupon screen lists the types too, but nobody creates these by hand.
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;

        if ($screen !== null && in_array($screen->id, ['shop_coupon', 'edit-shop_coupon'], true)) {
            return $types;
        }

        return $types + [self::TYPE => Settings::name()];
    }

    private function couponData(mixed $data, mixed $code): mixed
    {
        if ($code !== self::CODE || $this->wanted() === 0) {
            return $data;
        }

        return [
            'discount_type' => self::TYPE,
            // After a count the order must remember what was really taken.
            'amount' => Amount::toDecimal($this->lines === [] ? $this->wanted() : $this->used()),
        ];
    }

    private function sortLast(mixed $sort, \WC_Coupon $coupon): mixed
    {
        return $coupon->get_discount_type() === self::TYPE ? 99 : $sort;
    }

    /**
     * Every line first offers all that other coupons left of its price;
     * share() then takes the real sum from these offers.
     */
    private function offerWholePrice(mixed $discount, mixed $price, mixed $item, mixed $single, \WC_Coupon $coupon): mixed
    {
        return $coupon->get_discount_type() === self::TYPE ? $price : $discount;
    }

    /**
     * @param array<array-key, int|float> $offers Price of each line in cents.
     *
     * @return array<array-key, int|float>
     */
    private function share(array $offers, \WC_Coupon $coupon): array
    {
        if ($coupon->get_discount_type() !== self::TYPE) {
            return $offers;
        }

        $offers = array_map(static fn(int|float $offer): int => (int) $offer, $offers);
        $decimals = wc_get_price_decimals();
        $cent = Amount::step($decimals);

        if (isset($this->ofOrders[$coupon])) {
            return Portions::byWeight(intdiv(Amount::fromDecimal($coupon->get_amount()), $cent), $offers);
        }

        if ($this->counting !== [] && $this->counting[array_key_last($this->counting)] !== WC()->cart) {
            return array_map(static fn(): int => 0, $offers);
        }

        $this->allowed = $this->cap(array_sum($offers) * $cent);
        $parts = Portions::byWeight(intdiv(min($this->wanted(), $this->allowed), $cent), $offers);
        $this->lines = array_map(static fn(int $part): int => $part * $cent, $parts);

        return $parts;
    }

    private function markOrderCoupon(mixed $coupon): mixed
    {
        if ($coupon instanceof \WC_Coupon && $coupon->get_discount_type() === self::TYPE) {
            $this->ofOrders[$coupon] = true;
        }

        return $coupon;
    }

    private function label(string $label, mixed $coupon): string
    {
        return $coupon instanceof \WC_Coupon && $coupon->get_code() === self::CODE
            ? esc_html(Settings::name())
            : $label;
    }
}
