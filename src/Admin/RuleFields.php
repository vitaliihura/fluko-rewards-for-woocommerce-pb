<?php

declare(strict_types=1);

namespace Fluko\Rewards\Admin;

use Fluko\Rewards\Domain\Rule;
use Fluko\Rewards\Infrastructure\Orders\Rules;
use Fluko\Rewards\Kernel\Hooks;
use Fluko\Rewards\Kernel\Module;

defined('ABSPATH') || exit;

/**
 * The own bonus rule of a product, a variation or a category, on the
 * screens where the shop edits them.
 */
final class RuleFields implements Module
{
    private const FIELD = 'fluko_rewards_rule';
    private const VARIATION = 'fluko_rewards_variation_rule';
    private const NONCE = 'fluko_rewards_rule_nonce';

    /** The value is needed only for the two rules that have one. */
    private const CSS = '.fluko-rewards-rule:has(option[value=""]:checked) .fluko-rewards-rule__value,'
        . '.fluko-rewards-rule:has(option[value="none"]:checked) .fluko-rewards-rule__value{display:none}'
        . '.taxonomy-product_cat .fluko-rewards-rule__value{margin-top:8px}'
        . '.taxonomy-product_cat .fluko-rewards-rule__value input{display:block;width:8em}';

    public function __construct(private readonly Hooks $hooks) {}

    public function register(): void
    {
        $this->hooks->action('admin_enqueue_scripts', static function (): void {
            wp_add_inline_style('woocommerce_admin_styles', self::CSS);
        }, 20);
        $this->hooks->action('woocommerce_product_options_general_product_data', $this->showProduct(...), 10, 0);
        $this->hooks->action('woocommerce_admin_process_product_object', $this->saveProduct(...));
        $this->hooks->action('woocommerce_variation_options_pricing', $this->showVariation(...), 10, 3);
        $this->hooks->action('woocommerce_admin_process_variation_object', $this->saveVariation(...), 10, 2);
        // After the fields of WooCommerce.
        $this->hooks->action('product_cat_add_form_fields', $this->showNewCategory(...), 20, 0);
        $this->hooks->action('product_cat_edit_form_fields', $this->showCategory(...), 20);
        $this->hooks->action('created_product_cat', $this->saveCategory(...));
        $this->hooks->action('edited_product_cat', $this->saveCategory(...));
    }

    private function showProduct(): void
    {
        global $product_object;

        $rule = $product_object instanceof \WC_Product ? Rule::parse($product_object->get_meta(Rules::PRODUCT_META)) : null;

        // Products of another shop and groups are not sold themselves. Types
        // of other plugins keep the field, so they are not listed as shown.
        echo '<div class="options_group hide_if_external hide_if_grouped fluko-rewards-rule">';
        $this->productFields(self::FIELD, self::FIELD, $rule, __('As set for the category or the shop', 'fluko-rewards-for-woocommerce'), ['', '']);
        echo '</div>';
    }

    /**
     * @param array<string, mixed> $data
     */
    private function showVariation(int|string $loop, array $data, \WP_Post $post): void
    {
        echo '<div class="fluko-rewards-rule">';
        $this->productFields(
            self::VARIATION . '_' . (int) $loop,
            self::VARIATION . '[' . (int) $loop . ']',
            Rule::parse(get_post_meta($post->ID, Rules::PRODUCT_META, true)),
            __('Same as the product', 'fluko-rewards-for-woocommerce'),
            ['form-row form-row-first', 'form-row form-row-last'],
        );
        echo '</div>';
    }

    /**
     * @param array{string, string} $rows Classes of the two rows.
     */
    private function productFields(string $id, string $name, ?Rule $rule, string $inherit, array $rows): void
    {
        woocommerce_wp_select([
            'id' => $id . '_type',
            'name' => $name . '[type]',
            'label' => $this->label(),
            'options' => $this->types($inherit),
            'value' => $rule?->type() ?? '',
            'wrapper_class' => $rows[0],
        ]);
        woocommerce_wp_text_input([
            'id' => $id . '_value',
            'name' => $name . '[value]',
            'label' => $this->valueLabel(),
            // Not the decimal type of WooCommerce: its script drops a comma in
            // a shop with points, and 7,5 would turn into 75.
            'custom_attributes' => ['inputmode' => 'decimal'],
            'value' => wc_format_localized_decimal($rule?->value() ?? ''),
            'wrapper_class' => trim($rows[1] . ' fluko-rewards-rule__value'),
        ]);
    }

    private function showNewCategory(): void
    {
        ?>
        <div class="form-field fluko-rewards-rule">
            <label for="<?php echo esc_attr(self::FIELD); ?>_type"><?php echo esc_html($this->label()); ?></label>
            <?php $this->categoryFields(null); ?>
        </div>
        <?php
    }

    private function showCategory(\WP_Term $term): void
    {
        ?>
        <tr class="form-field fluko-rewards-rule">
            <th scope="row"><label for="<?php echo esc_attr(self::FIELD); ?>_type"><?php echo esc_html($this->label()); ?></label></th>
            <td><?php $this->categoryFields(Rule::parse(get_term_meta($term->term_id, Rules::TERM_META, true))); ?></td>
        </tr>
        <?php
    }

    private function categoryFields(?Rule $rule): void
    {
        wp_nonce_field(self::NONCE, self::NONCE, false);
        ?>
        <select id="<?php echo esc_attr(self::FIELD); ?>_type" name="<?php echo esc_attr(self::FIELD); ?>[type]" class="postform">
            <?php foreach ($this->types(__('As set for the parent category or the shop', 'fluko-rewards-for-woocommerce')) as $type => $label) : ?>
                <option value="<?php echo esc_attr($type); ?>" <?php selected($rule?->type() ?? '', $type); ?>><?php echo esc_html($label); ?></option>
            <?php endforeach; ?>
        </select>
        <div class="fluko-rewards-rule__value">
            <label for="<?php echo esc_attr(self::FIELD); ?>_value"><?php echo esc_html($this->valueLabel()); ?></label>
            <input type="text" inputmode="decimal" id="<?php echo esc_attr(self::FIELD); ?>_value" name="<?php echo esc_attr(self::FIELD); ?>[value]"
                value="<?php echo esc_attr(wc_format_localized_decimal($rule?->value() ?? '')); ?>">
        </div>
        <p class="description"><?php esc_html_e('Works for subcategories too. A product with a rule of its own keeps it, a product in several categories gets the best offer.', 'fluko-rewards-for-woocommerce'); ?></p>
        <?php
    }

    private function saveProduct(\WC_Product $product): void
    {
        // WooCommerce checked the nonce and the capability before this hook.
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- read() cleans it.
        $this->saveTo($product, $_POST[self::FIELD] ?? null);
    }

    private function saveVariation(\WC_Product_Variation $variation, int|string $loop): void
    {
        // WooCommerce checked the nonce and the capability before this hook.
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- read() cleans it.
        $this->saveTo($variation, $_POST[self::VARIATION][(int) $loop] ?? null);
    }

    private function saveTo(\WC_Product $product, mixed $posted): void
    {
        $stored = $this->read($posted);

        if ($stored === null) {
            return;
        }

        if ($stored === false) {
            \WC_Admin_Meta_Boxes::add_error(sprintf(
                /* translators: %s: product name. */
                __('The bonus rule of "%s" was not changed: enter a number, for example 5.', 'fluko-rewards-for-woocommerce'),
                $product->get_name(),
            ));
        } elseif ($stored === '') {
            $product->delete_meta_data(Rules::PRODUCT_META);
        } else {
            $product->update_meta_data(Rules::PRODUCT_META, $stored);
        }
    }

    private function saveCategory(int $termId): void
    {
        $nonce = isset($_POST[self::NONCE]) ? sanitize_key(wp_unslash($_POST[self::NONCE])) : '';

        // Categories are also made by imports and other code, without the form.
        if ($termId < 1 || wp_verify_nonce($nonce, self::NONCE) === false || ! current_user_can('edit_term', $termId)) {
            return;
        }

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- read() cleans it.
        $stored = $this->read($_POST[self::FIELD] ?? null);

        if ($stored === '') {
            delete_term_meta($termId, Rules::TERM_META);
        } elseif (is_string($stored)) {
            update_term_meta($termId, Rules::TERM_META, $stored);
        }
    }

    /**
     * @return string|false|null The rule to store, empty for no own rule;
     *                           false when the number is wrong, null when the form had no field.
     */
    private function read(mixed $posted): string|false|null
    {
        if (! is_array($posted) || ! is_string($posted['type'] ?? null) || ! is_string($posted['value'] ?? '')) {
            return null;
        }

        $type = sanitize_key(wp_unslash($posted['type']));

        return $type === ''
            ? ''
            : Rule::build($type, sanitize_text_field(wp_unslash($posted['value'] ?? '')))?->stored() ?? false;
    }

    private function label(): string
    {
        /* translators: %s: the name of the bonuses, for example "Bonuses" or "Cashback". */
        return sprintf(__('%s for a purchase', 'fluko-rewards-for-woocommerce'), Settings::name());
    }

    private function valueLabel(): string
    {
        return __('Percent or amount', 'fluko-rewards-for-woocommerce');
    }

    /**
     * @return array<string, string>
     */
    private function types(string $inherit): array
    {
        return [
            '' => $inherit,
            Rule::PERCENT => __('Percent of the price paid', 'fluko-rewards-for-woocommerce'),
            Rule::FIXED => __('Fixed amount for each piece', 'fluko-rewards-for-woocommerce'),
            Rule::NONE => __('Nothing', 'fluko-rewards-for-woocommerce'),
        ];
    }
}
