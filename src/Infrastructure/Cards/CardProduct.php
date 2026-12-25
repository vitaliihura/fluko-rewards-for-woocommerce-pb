<?php

declare(strict_types=1);

namespace Fluko\Rewards\Infrastructure\Cards;

use Fluko\Rewards\Admin\Settings;
use Fluko\Rewards\Frontend\SpendField;
use Fluko\Rewards\Frontend\TemplateLoader;
use Fluko\Rewards\Kernel\Hooks;
use Fluko\Rewards\Kernel\Module;

defined('ABSPATH') || exit;

/**
 * A gift card is a usual product with a tick in "Product data". Its price is
 * what the card holds; a variable product gives a choice of sums.
 *
 * A card is money for later, not goods: no tax and no delivery, coupons and
 * bonuses do not make it cheaper, and it brings no bonuses. The purchase paid
 * with the card has all of that.
 */
final class CardProduct implements Module
{
    public const META = '_fluko_rewards_card';
    public const TO = 'fluko_rewards_to';
    public const MESSAGE = 'fluko_rewards_message';
    public const MESSAGE_LENGTH = 300;

    public function __construct(
        private readonly Hooks $hooks,
        private readonly TemplateLoader $templates,
    ) {}

    public function register(): void
    {
        $this->hooks->filter('product_type_options', $this->addOption(...));
        $this->hooks->action('woocommerce_admin_process_product_object', $this->save(...));

        foreach (['product', 'product_variation'] as $type) {
            $this->hooks->filter("woocommerce_{$type}_get_tax_status", static fn(mixed $status, \WC_Product $product): mixed => self::is($product) ? 'none' : $status, 10, 2);
            $this->hooks->filter("woocommerce_{$type}_get_virtual", static fn(mixed $virtual, \WC_Product $product): mixed => self::is($product) ? true : $virtual, 10, 2);
        }

        // An order of cards alone has nothing to pack.
        $this->hooks->filter('woocommerce_order_item_needs_processing', static fn(mixed $needs, mixed $product): mixed => self::is($product) ? false : $needs, 10, 2);
        $this->hooks->filter('woocommerce_is_purchasable', static fn(mixed $can, mixed $product): mixed => self::is($product) && ! self::on() ? false : $can, 10, 2);
        $this->hooks->filter('woocommerce_coupon_get_items_to_apply', static fn(array $items): array => array_values(array_filter($items, static fn(object $item): bool => ! self::is($item->product ?? null))));

        $this->hooks->action('woocommerce_before_add_to_cart_button', $this->showFields(...), 10, 0);
        $this->hooks->filter('woocommerce_add_to_cart_validation', $this->validate(...), 10, 2);
        $this->hooks->filter('woocommerce_add_cart_item_data', $this->remember(...), 10, 2);
        $this->hooks->filter('woocommerce_get_item_data', $this->describe(...), 10, 2);
        $this->hooks->action('woocommerce_checkout_create_order_line_item', $this->fillLine(...), 10, 3);
        $this->hooks->filter('woocommerce_order_item_display_meta_key', static fn(mixed $label, mixed $meta): mixed => self::labels()[$meta->key ?? ''] ?? $label, 10, 2);
    }

    /**
     * Whether the shop sells and accepts cards now.
     */
    public static function on(): bool
    {
        $settings = Settings::all();

        return $settings['enabled'] && $settings['cards'];
    }

    public static function is(mixed $product): bool
    {
        if (! $product instanceof \WC_Product) {
            return false;
        }

        return get_post_meta($product->is_type('variation') ? $product->get_parent_id() : $product->get_id(), self::META, true) === 'yes';
    }

    /**
     * An order remembers that it was a card. Only an order typed in by the
     * shop asks the product.
     */
    public static function isLine(\WC_Order_Item_Product $item, \WC_Order $order): bool
    {
        return $item->get_meta(self::META) === 'yes' || ($order->get_created_via() === 'admin' && self::is($item->get_product()));
    }

    /**
     * @param array<string, array<string, string>> $options
     *
     * @return array<string, array<string, string>>
     */
    private function addOption(array $options): array
    {
        global $product_object;

        if (! self::on() && ! self::is($product_object)) {
            return $options;
        }

        return $options + ['fluko_rewards_card' => [
            'id' => self::META,
            'wrapper_class' => 'show_if_simple show_if_variable',
            'label' => __('Gift card', 'fluko-rewards-for-woocommerce'),
            'description' => __('The buyer gets a code by email. The card holds what was paid for it.', 'fluko-rewards-for-woocommerce'),
            'default' => 'no',
        ]];
    }

    private function save(\WC_Product $product): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce has checked it before this hook.
        if (isset($_POST[self::META]) && $product->is_type(['simple', 'variable'])) {
            $product->update_meta_data(self::META, 'yes');
        } else {
            $product->delete_meta_data(self::META);
        }
    }

    private function showFields(): void
    {
        global $product;

        if (! self::is($product)) {
            return;
        }

        // The form can stand on any page as a block.
        wp_enqueue_style(SpendField::HANDLE);
        $args = ['to' => self::typed(self::TO), 'message' => self::typed(self::MESSAGE), 'length' => self::MESSAGE_LENGTH];

        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the template escapes its values.
        echo $this->templates->render('card-fields', $args);
    }

    private function validate(mixed $valid, int $productId): mixed
    {
        $to = self::typed(self::TO);

        if ($to === '' || is_email($to) !== false || ! self::is(wc_get_product($productId))) {
            return $valid;
        }

        wc_add_notice(__('Check the email address of the recipient.', 'fluko-rewards-for-woocommerce'), 'error');

        return false;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function remember(array $data, int $productId): array
    {
        if (self::is(wc_get_product($productId))) {
            foreach ([self::TO, self::MESSAGE] as $key) {
                $value = self::typed($key);

                if ($value !== '') {
                    $data[$key] = $value;
                }
            }
        }

        return $data;
    }

    /**
     * @param list<array<string, string>> $rows
     * @param array<string, mixed>        $line
     *
     * @return list<array<string, string>>
     */
    private function describe(array $rows, array $line): array
    {
        foreach (self::labels() as $key => $label) {
            if (is_string($line[$key] ?? null)) {
                $rows[] = ['key' => $label, 'value' => esc_html($line[$key])];
            }
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $line
     */
    private function fillLine(\WC_Order_Item_Product $item, string $key, array $line): void
    {
        if (! self::is($line['data'] ?? null)) {
            return;
        }

        $item->update_meta_data(self::META, 'yes');

        foreach (array_keys(self::labels()) as $name) {
            if (is_string($line[$name] ?? null)) {
                $item->update_meta_data($name, $line[$name]);
            }
        }
    }

    /**
     * What the buyer types, by the name of the field.
     *
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return [
            self::TO => __('Recipient', 'fluko-rewards-for-woocommerce'),
            self::MESSAGE => __('Message', 'fluko-rewards-for-woocommerce'),
        ];
    }

    private static function typed(string $key): string
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- adding to the cart has no nonce in WooCommerce either.
        $value = isset($_REQUEST[$key]) && is_string($_REQUEST[$key]) ? sanitize_textarea_field(wp_unslash($_REQUEST[$key])) : '';
        // phpcs:enable

        return trim(mb_substr($value, 0, $key === self::TO ? 190 : self::MESSAGE_LENGTH));
    }
}
