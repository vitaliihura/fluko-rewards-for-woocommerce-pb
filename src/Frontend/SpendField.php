<?php

declare(strict_types=1);

namespace Fluko\Rewards\Frontend;

use Fluko\Rewards\Admin\Settings;
use Fluko\Rewards\Infrastructure\Cards\CardPayment;
use Fluko\Rewards\Infrastructure\Cards\CardProduct;
use Fluko\Rewards\Infrastructure\Cart\CartBonuses;
use Fluko\Rewards\Infrastructure\Cart\SpendOffer;
use Fluko\Rewards\Kernel\Hooks;
use Fluko\Rewards\Kernel\Module;
use Fluko\Rewards\Kernel\PluginInfo;

defined('ABSPATH') || exit;

/**
 * The bonus and the gift card fields on the classic cart and checkout pages.
 */
final class SpendField implements Module
{
    public const HANDLE = 'fluko-rewards-storefront';
    public const AJAX = 'fluko_rewards_spend';

    public function __construct(
        private readonly PluginInfo $info,
        private readonly Hooks $hooks,
        private readonly TemplateLoader $templates,
        private readonly SpendOffer $offer,
        private readonly CardPayment $cards,
    ) {}

    public function register(): void
    {
        $this->hooks->action('wp_enqueue_scripts', $this->enqueueStyle(...));
        // Above the checkout button, and between the order and the payment.
        $this->hooks->action('woocommerce_proceed_to_checkout', $this->show(...), 5);
        $this->hooks->action('woocommerce_checkout_order_review', $this->show(...), 15);
        $this->hooks->action('woocommerce_cart_totals_before_order_total', $this->showCardRows(...), 10, 0);
        $this->hooks->action('woocommerce_review_order_before_order_total', $this->showCardRows(...), 10, 0);
        $this->hooks->filter('woocommerce_update_order_review_fragments', $this->addFragment(...));
        $this->hooks->filter('woocommerce_cart_totals_coupon_html', $this->hideRemoveLink(...), 10, 3);
        $this->hooks->action('wc_ajax_' . self::AJAX, $this->handle(...));
    }

    /**
     * The other parts of the storefront take the same files by the handle.
     */
    private function enqueueStyle(): void
    {
        $this->registerAssets();

        if (is_product() || is_cart() || is_checkout() || is_account_page()) {
            wp_enqueue_style(self::HANDLE);
        }
    }

    /**
     * A block theme draws the page before wp_enqueue_scripts, so the field
     * may need the script earlier. A second call changes nothing.
     */
    private function registerAssets(): void
    {
        wp_register_style(self::HANDLE, $this->info->url() . 'assets/dist/storefront.css', [], $this->version());
        wp_register_script(
            self::HANDLE,
            $this->info->url() . 'assets/dist/storefront.js',
            ['jquery'],
            $this->version(),
            ['strategy' => 'defer', 'in_footer' => true],
        );
    }

    private function show(): void
    {
        $parts = $this->parts();

        if ($parts === []) {
            return;
        }

        $this->registerAssets();
        wp_enqueue_script(self::HANDLE);
        wp_localize_script(self::HANDLE, 'flukoRewards', [
            'url' => \WC_AJAX::get_endpoint(self::AJAX),
            'nonce' => wp_create_nonce(self::AJAX),
        ]);

        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the template escapes its values.
        echo implode('', $parts);
    }

    /**
     * Guests have no bonuses, but may have a gift card.
     *
     * @return array<string, string> Markup by the selector that finds it.
     */
    private function parts(): array
    {
        return (is_user_logged_in() ? ['[data-fluko-rewards-spend]' => $this->html()] : [])
            + (CardProduct::on() ? ['[data-fluko-rewards-cards]' => $this->cardsHtml()] : []);
    }

    private function cardsHtml(): string
    {
        $data = $this->cards->data();

        return $data === null
            ? '<div data-fluko-rewards-cards hidden></div>'
            : $this->templates->render('cards', $data + ['message' => $this->cards->message()]);
    }

    private function showCardRows(): void
    {
        foreach ($this->cards->data()['cards'] ?? [] as $card) {
            printf('<tr class="fluko-rewards-card-row"><th>%1$s</th><td data-title="%1$s">%2$s</td></tr>', esc_html($card['label']), esc_html($card['amount']));
        }
    }

    private function html(): string
    {
        $data = $this->offer->data();

        // The empty element stays, so the field can appear when the cart changes.
        return $data === null
            ? '<div data-fluko-rewards-spend hidden></div>'
            : $this->templates->render('spend', $data + ['name' => Settings::name(), 'message' => $this->offer->message()]);
    }

    /**
     * @param array<string, string> $fragments
     *
     * @return array<string, string>
     */
    private function addFragment(array $fragments): array
    {
        return $fragments + $this->parts();
    }

    /**
     * The field has its own remove button, and the link of WooCommerce would
     * answer with "Coupon has been removed".
     */
    private function hideRemoveLink(string $html, \WC_Coupon $coupon, string $amount): string
    {
        return $coupon->get_code() === CartBonuses::CODE ? $amount : $html;
    }

    private function handle(): void
    {
        if (check_ajax_referer(self::AJAX, 'nonce', false) === false) {
            $this->offer->say(__('The page is out of date. Please reload it and try again.', 'fluko-rewards-for-woocommerce'));
        } elseif (isset($_POST['card'])) {
            $this->cards->add(sanitize_text_field(wp_unslash($_POST['card'])));
        } elseif (isset($_POST['drop'])) {
            $this->cards->remove(absint(wp_unslash($_POST['drop'])));
        } else {
            $this->offer->apply(isset($_POST['amount']) ? sanitize_text_field(wp_unslash($_POST['amount'])) : '');
        }

        wp_send_json_success();
    }

    private function version(): string
    {
        $file = $this->info->dir() . 'assets/dist/storefront.asset.php';
        $asset = is_readable($file) ? require $file : [];

        return is_array($asset) && isset($asset['version']) ? (string) $asset['version'] : $this->info->version;
    }
}
