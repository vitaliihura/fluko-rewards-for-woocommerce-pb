<?php

declare(strict_types=1);

namespace Fluko\Rewards\Admin;

use Fluko\Rewards\Domain\CardCode;
use Fluko\Rewards\Infrastructure\Cards\Cards;
use Fluko\Rewards\Infrastructure\Cart\SpendOffer;
use Fluko\Rewards\Infrastructure\Ledger\Ledger;
use Fluko\Rewards\Infrastructure\Orders\OrderBonuses;
use Fluko\Rewards\Infrastructure\Orders\OrderCards;
use Fluko\Rewards\Infrastructure\Orders\Statement;
use Fluko\Rewards\Kernel\Admin\AdminUi;
use Fluko\Rewards\Kernel\Hooks;
use Fluko\Rewards\Kernel\Module;
use Fluko\Rewards\Kernel\PluginInfo;

defined('ABSPATH') || exit;

/**
 * The box on the order screen: what the order brings, what was paid with
 * bonuses and the balance of the customer. Works with both order storages.
 */
final class OrderBox implements Module
{
    private const BOX = 'fluko-rewards-order';

    public function __construct(
        private readonly PluginInfo $info,
        private readonly Hooks $hooks,
        private readonly AdminUi $adminUi,
        private readonly Ledger $ledger,
        private readonly OrderBonuses $orders,
        private readonly Cards $cards,
    ) {}

    public function register(): void
    {
        $this->hooks->action('add_meta_boxes', $this->add(...), 10, 2);
    }

    private function add(string $screen, mixed $postOrOrder = null): void
    {
        $order = self::order($postOrOrder);

        // An order that has nothing to do with bonuses gets no box.
        if ($order === null || $screen !== wc_get_page_screen_id('shop-order') || ! $this->concerns($order)) {
            return;
        }

        add_meta_box(self::BOX, esc_html(Settings::name()), $this->render(...), $screen, 'side', 'default');
        $this->adminUi->enqueue();
    }

    private function concerns(\WC_Order $order): bool
    {
        if ($this->ledger->orderUser($order->get_id()) > 0 || $this->cardsOf($order) !== []) {
            return true;
        }

        foreach ($order->get_items() as $item) {
            if ((float) $item->get_meta(OrderBonuses::EARN_META) > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, array<int, string>> Labels with the cards under them.
     */
    private function cardsOf(\WC_Order $order): array
    {
        return array_filter([
            __('Gift cards sold', 'fluko-rewards-for-woocommerce') => array_map(CardCode::mask(...), array_column($this->cards->bought($order->get_id()), 'code', 'id')),
            __('Paid with gift cards', 'fluko-rewards-for-woocommerce') => array_column(OrderCards::parts($order), 'mask', 'id'),
        ]);
    }

    private function render(mixed $postOrOrder): void
    {
        $order = self::order($postOrOrder);

        if ($order === null) {
            return;
        }

        $summary = $this->orders->summary($order);
        $user = $summary['user'] > 0 ? get_userdata($summary['user']) : false;
        ?>
        <div class="fluko-admin fluko-admin--box">
            <dl class="fluko-facts">
                <dt><?php esc_html_e('For this order', 'fluko-rewards-for-woocommerce'); ?></dt>
                <dd><?php echo esc_html(self::earned($summary, $user !== false)); ?></dd>
                <?php if ($summary['spent'] !== 0 || $summary['returned']) : ?>
                    <dt><?php esc_html_e('Paid with bonuses', 'fluko-rewards-for-woocommerce'); ?></dt>
                    <dd><?php echo esc_html($summary['returned'] ? __('Given back', 'fluko-rewards-for-woocommerce') : SpendOffer::format($summary['spent'])); ?></dd>
                <?php endif; ?>
                <?php if ($user !== false) : ?>
                    <dt><?php esc_html_e('Balance now', 'fluko-rewards-for-woocommerce'); ?></dt>
                    <dd>
                        <?php if (current_user_can($this->info->capability)) : ?>
                            <a href="<?php echo esc_url(AccountsTab::url(['customer' => $summary['user']])); ?>"><?php echo esc_html(SpendOffer::format($this->ledger->balance($summary['user']))); ?></a>
                        <?php else : ?>
                            <?php echo esc_html(SpendOffer::format($this->ledger->balance($summary['user']))); ?>
                        <?php endif; ?>
                    </dd>
                <?php endif; ?>
                <?php foreach ($this->cardsOf($order) as $label => $cards) : ?>
                    <dt><?php echo esc_html($label); ?></dt>
                    <dd>
                        <?php foreach ($cards as $id => $mask) : ?>
                            <?php if (current_user_can($this->info->capability)) : ?>
                                <a class="fluko-rewards__reason" href="<?php echo esc_url(CardsTab::url(['card' => $id])); ?>"><?php echo esc_html($mask); ?></a>
                            <?php else : ?>
                                <span class="fluko-rewards__reason"><?php echo esc_html($mask); ?></span>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </dd>
                <?php endforeach; ?>
            </dl>
        </div>
        <?php
    }

    /**
     * @param array{earned: int, pending: int, due: int|null} $summary
     */
    private static function earned(array $summary, bool $customer): string
    {
        if (! $customer) {
            return __('Nothing, the order has no customer account', 'fluko-rewards-for-woocommerce');
        }

        $parts = [];

        if ($summary['earned'] !== 0 || $summary['pending'] === 0) {
            $parts[] = $summary['earned'] === 0
                ? __('Nothing', 'fluko-rewards-for-woocommerce')
                : '+' . SpendOffer::format($summary['earned']);
        }

        if ($summary['pending'] > 0) {
            $parts[] = '+' . SpendOffer::format($summary['pending']) . ', ' . ($summary['due'] === null
                ? __('waits for the order to be completed', 'fluko-rewards-for-woocommerce')
                /* translators: %s: date. */
                : sprintf(__('available on %s', 'fluko-rewards-for-woocommerce'), Statement::date($summary['due'])));
        }

        return implode('; ', $parts);
    }

    private static function order(mixed $postOrOrder): ?\WC_Order
    {
        $order = $postOrOrder instanceof \WP_Post ? wc_get_order($postOrOrder->ID) : $postOrOrder;

        return $order instanceof \WC_Order ? $order : null;
    }
}
