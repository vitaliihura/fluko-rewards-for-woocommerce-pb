<?php

declare(strict_types=1);

namespace Fluko\Rewards\Infrastructure\Orders;

use Fluko\Rewards\Admin\Settings;
use Fluko\Rewards\Domain\Amount;
use Fluko\Rewards\Domain\Rule;
use Fluko\Rewards\Extension\PublicHooks;
use Fluko\Rewards\Infrastructure\Cards\CardProduct;

defined('ABSPATH') || exit;

/**
 * Finds the rule of a product. The product comes first, then its categories
 * with their parents, then the rule of the whole shop.
 */
final class Rules
{
    public const PRODUCT_META = '_fluko_rewards_rule';
    public const TERM_META = 'fluko_rewards_rule';

    /**
     * @param int $userId Zero for a guest, who sees what an account would bring.
     */
    public function bonus(\WC_Product $product, int $paid, float $quantity, int $userId): int
    {
        // The purchase paid with the card brings bonuses, the card does not.
        if (CardProduct::is($product)) {
            return 0;
        }

        $decimals = wc_get_price_decimals();
        $amount = PublicHooks::filter(
            PublicHooks::EARN_AMOUNT,
            (float) ($this->byRule($product, $paid, $quantity, $decimals) / Amount::SCALE),
            PublicHooks::notNegative(...),
            $product,
            (float) ($paid / Amount::SCALE),
            $quantity,
            $userId,
        );

        return Amount::round($amount * Amount::SCALE, $decimals);
    }

    private function byRule(\WC_Product $product, int $paid, float $quantity, int $decimals): int
    {
        $own = Rule::parse($product->get_meta(self::PRODUCT_META));
        $productId = $product->get_id();

        if ($product->is_type('variation')) {
            $productId = $product->get_parent_id();
            $own ??= Rule::parse(get_post_meta($productId, self::PRODUCT_META, true));
        }

        if ($own !== null) {
            return $own->bonus($paid, $quantity, $decimals);
        }

        $best = null;

        // A product in several categories gets the best of their offers.
        foreach (wc_get_product_term_ids($productId, 'product_cat') as $termId) {
            $rule = $this->ofCategory((int) $termId);

            if ($rule !== null) {
                $best = max((int) $best, $rule->bonus($paid, $quantity, $decimals));
            }
        }

        return $best ?? Rule::percent((float) Settings::all()['percent'])->bonus($paid, $quantity, $decimals);
    }

    /**
     * "Clothes" also sets the rule for "Clothes > Jackets", until jackets
     * have their own.
     */
    private function ofCategory(int $termId): ?Rule
    {
        foreach ([$termId, ...get_ancestors($termId, 'product_cat', 'taxonomy')] as $id) {
            $rule = Rule::parse(get_term_meta((int) $id, self::TERM_META, true));

            if ($rule !== null) {
                return $rule;
            }
        }

        return null;
    }
}
