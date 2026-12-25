<?php

declare(strict_types=1);

namespace Fluko\Rewards\Frontend;

use Fluko\Rewards\Admin\Settings;
use Fluko\Rewards\Infrastructure\Cart\EarnOffer;
use Fluko\Rewards\Infrastructure\Cart\SpendOffer;
use Fluko\Rewards\Kernel\Hooks;
use Fluko\Rewards\Kernel\Module;

defined('ABSPATH') || exit;

/**
 * Tells how many bonuses a purchase brings: on the product page and in the
 * totals of the classic cart and checkout. A guest also learns that it takes
 * an account.
 */
final class EarnInfo implements Module
{
    public const VARIATION_KEY = 'fluko_rewards_earn';

    public function __construct(
        private readonly Hooks $hooks,
        private readonly TemplateLoader $templates,
        private readonly EarnOffer $offer,
    ) {}

    public function register(): void
    {
        // The classic template and both add to cart blocks run this hook. For
        // a variable product it comes after the choice of the variation.
        $this->hooks->action('woocommerce_before_add_to_cart_button', $this->onProduct(...), 5);
        $this->hooks->filter('woocommerce_available_variation', $this->addToVariation(...), 10, 3);
        $this->hooks->action('woocommerce_cart_totals_after_order_total', fn() => $this->inTotals(self::hint()));
        // The checkout has a login and a sign-up of its own, a link would only
        // lead away from the filled form.
        $this->hooks->action('woocommerce_review_order_after_order_total', fn() => $this->inTotals(self::hint(false)));
    }

    /**
     * What a guest has to know, null for a customer.
     *
     * @return array{text: string, url: string, link: string}|null
     */
    public static function hint(bool $withLink = true): ?array
    {
        if (is_user_logged_in()) {
            return null;
        }

        $canRegister = get_option('woocommerce_enable_myaccount_registration') === 'yes' || get_option('woocommerce_enable_signup_and_login_from_checkout') === 'yes';
        $welcome = $canRegister ? Settings::amount('register', 0) : 0;

        return [
            'text' => $welcome === 0
                ? __('Credited to customers with an account.', 'fluko-rewards-for-woocommerce')
                : sprintf(
                    /* translators: %s: number with a plus sign, for example "+5.00". */
                    __('Credited to customers with an account. A new account brings %s more.', 'fluko-rewards-for-woocommerce'),
                    '+' . SpendOffer::format($welcome),
                ),
            'url' => $withLink ? wc_get_page_permalink('myaccount') : '',
            'link' => get_option('woocommerce_enable_myaccount_registration') === 'yes'
                ? __('Log in or register', 'fluko-rewards-for-woocommerce')
                : __('Log in', 'fluko-rewards-for-woocommerce'),
        ];
    }

    private function onProduct(): void
    {
        global $product;

        if (! $product instanceof \WC_Product || ! Settings::all()['enabled']) {
            return;
        }

        $variable = $product instanceof \WC_Product_Variable;
        $offers = $variable ? $this->variations($product) : [$this->offer->forProduct($product)];
        $text = $offers === [] ? '' : self::text(max($offers), min($offers) !== max($offers));

        if ($text === '' && ! $variable) {
            return;
        }

        wp_enqueue_style(SpendField::HANDLE);

        if ($variable) {
            wp_enqueue_script(SpendField::HANDLE);
        }

        $args = [
            'text' => $text,
            'hint' => self::hint(),
            'variations' => $variable ? array_map(static fn(int $offer): string => self::text($offer), $offers) : [],
        ];

        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the template escapes its values.
        echo $this->templates->render('earn-product', $args);
    }

    /**
     * Before a variation is chosen the page shows the best of them. A product
     * with a lot of variations loads them one by one, so there the line waits
     * for the choice, like WooCommerce itself does.
     *
     * @return array<int, int> Offers by the id of the variation.
     */
    private function variations(\WC_Product_Variable $product): array
    {
        $children = $product->get_visible_children();

        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- the filter of WooCommerce.
        if (count($children) > (int) apply_filters('woocommerce_ajax_variation_threshold', 30, $product)) {
            return [];
        }

        $offers = [];

        foreach ($children as $id) {
            $variation = wc_get_product($id);

            if ($variation instanceof \WC_Product && $variation->is_purchasable()) {
                $offers[$variation->get_id()] = $this->offer->forProduct($variation);
            }
        }

        return $offers;
    }

    private function addToVariation(mixed $data, mixed $parent, mixed $variation): mixed
    {
        if (is_array($data) && $variation instanceof \WC_Product) {
            $data[self::VARIATION_KEY] = self::text($this->offer->forProduct($variation));
        }

        return $data;
    }

    /**
     * @param array{text: string, url: string, link: string}|null $hint
     */
    private function inTotals(?array $hint): void
    {
        $earn = $this->offer->forCart();

        if ($earn <= 0) {
            return;
        }

        $html = $this->templates->render('earn-total', [
            'label' => self::orderLabel(),
            'amount' => '+' . SpendOffer::format($earn),
            'hint' => $hint,
        ]);

        echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in the template.
    }

    public static function orderLabel(): string
    {
        /* translators: %s: the name of the bonuses, for example "Bonuses" or "Cashback". */
        return sprintf(__('%s for this order', 'fluko-rewards-for-woocommerce'), Settings::name());
    }

    private static function text(int $units, bool $upTo = false): string
    {
        if ($units <= 0) {
            return '';
        }

        return sprintf(
            $upTo
                /* translators: 1: the name of the bonuses, for example "Bonuses" or "Cashback", 2: number. */
                ? __('%1$s for this product: up to +%2$s', 'fluko-rewards-for-woocommerce')
                /* translators: 1: the name of the bonuses, for example "Bonuses" or "Cashback", 2: number. */
                : __('%1$s for this product: +%2$s', 'fluko-rewards-for-woocommerce'),
            Settings::name(),
            SpendOffer::format($units),
        );
    }
}
