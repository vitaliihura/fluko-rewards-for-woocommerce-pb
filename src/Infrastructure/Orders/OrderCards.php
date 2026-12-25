<?php

declare(strict_types=1);

namespace Fluko\Rewards\Infrastructure\Orders;

use Fluko\Rewards\Domain\Amount;
use Fluko\Rewards\Domain\CardCode;
use Fluko\Rewards\Domain\NotEnoughOnCard;
use Fluko\Rewards\Infrastructure\Cards\Cards;
use Fluko\Rewards\Infrastructure\Ledger\LedgerBusy;
use Fluko\Rewards\Kernel\Hooks;
use Fluko\Rewards\Kernel\Module;

defined('ABSPATH') || exit;

/**
 * Orders paid with gift cards.
 *
 * The order remembers which card pays how much, and its total is what is
 * left for the payment method, so every payment plugin asks for the right
 * sum. The cards follow the order the same way the bonuses do.
 */
final class OrderCards implements Module
{
    public const DUE_ACTION = 'fluko_rewards_card_payment_due';

    /** Which cards pay, in the order they were added. */
    private const PARTS = '_fluko_rewards_cards';
    /** The part of a refund that goes back to the cards. */
    private const BACK = '_fluko_rewards_cards_back';
    private const GIVES_BACK = ['auto-draft', 'checkout-draft', 'cancelled', 'refunded'];

    /** @var array<int, true> Orders whose parts have changed and are not saved yet. */
    private array $changed = [];

    public function __construct(
        private readonly Hooks $hooks,
        private readonly Cards $cards,
    ) {}

    public function register(): void
    {
        $this->hooks->action('woocommerce_order_after_calculate_totals', $this->subtract(...), 10, 2);
        $this->hooks->action('woocommerce_after_order_object_save', function (\WC_Abstract_Order $order): void {
            if (isset($this->changed[$order->get_id()])) {
                unset($this->changed[$order->get_id()]);
                $this->sync($order->get_id());
            }
        });
        $this->hooks->action('woocommerce_order_status_changed', $this->sync(...));
        $this->hooks->action('woocommerce_order_refunded', $this->sync(...));
        $this->hooks->action('woocommerce_refund_deleted', fn(int $refundId, int $orderId) => $this->sync($orderId), 10, 2);
        $this->hooks->action(self::DUE_ACTION, $this->sync(...));

        foreach (['woocommerce_trash_order', 'woocommerce_untrash_order', 'trashed_post', 'untrashed_post'] as $hook) {
            $this->hooks->action($hook, $this->sync(...));
        }

        foreach (['woocommerce_before_delete_order', 'before_delete_post'] as $hook) {
            $this->hooks->action($hook, fn(int $orderId) => $this->sync($orderId, true));
        }

        $this->hooks->filter('woocommerce_get_order_item_totals', $this->addRows(...), 20, 2);
        $this->hooks->action('woocommerce_admin_order_totals_after_tax', $this->showInAdmin(...));
        $this->hooks->action('woocommerce_admin_order_totals_after_total', $this->explainRefund(...));
        $this->hooks->action('woocommerce_after_order_refund_item_name', static function (mixed $refund): void {
            if ($refund instanceof \WC_Order_Refund && self::back($refund) > 0) {
                printf(
                    '<p class="description">%s: %s</p>',
                    esc_html__('Returned to the gift card', 'fluko-rewards-for-woocommerce'),
                    esc_html(Money::text(self::back($refund), $refund->get_currency())),
                );
            }
        });
    }

    /**
     * @return list<array{id: int, mask: string, amount: int}>
     */
    public static function parts(\WC_Order $order): array
    {
        $parts = $order->get_meta(self::PARTS);

        return is_array($parts) ? array_values($parts) : [];
    }

    public static function paid(\WC_Order $order): int
    {
        return array_sum(array_column(self::parts($order), 'amount'));
    }

    public static function back(\WC_Order_Refund $refund): int
    {
        return (int) $refund->get_meta(self::BACK);
    }

    public static function giveBack(\WC_Order_Refund $refund, int $units): void
    {
        $refund->update_meta_data(self::BACK, (string) $units);
    }

    /**
     * What a refund could still bring back to the cards.
     */
    public static function refundable(\WC_Order $order): int
    {
        return max(0, self::paid($order) - array_sum(array_map(self::back(...), $order->get_refunds())));
    }

    /**
     * Writes down what the cards pay. The total must be without it already.
     *
     * @param list<array{id: int, mask: string, amount: int}> $parts
     */
    public static function write(\WC_Order $order, array $parts): void
    {
        if ($parts === []) {
            $order->delete_meta_data(self::PARTS);
        } else {
            $order->update_meta_data(self::PARTS, array_map(static fn(array $part): array => ['id' => $part['id'], 'mask' => $part['mask'], 'amount' => $part['amount']], $parts));
        }
    }

    /**
     * The same for an order whose total WooCommerce has added up from its
     * lines, as the block checkout does.
     *
     * @param list<array{id: int, mask: string, amount: int}> $parts
     */
    public static function apply(\WC_Order $order, array $parts): void
    {
        $total = Amount::fromDecimal((float) $order->get_total('edit')) + self::paid($order);
        self::write($order, $parts);
        $order->set_total((string) (max(0, $total - self::paid($order)) / Amount::SCALE));
    }

    /**
     * Takes the money of a new order from the cards before the rest is paid.
     *
     * @throws NotEnoughOnCard When another order was faster or the shop has blocked the card.
     */
    public function take(\WC_Order $order): void
    {
        $this->settle($order->get_id(), false, true);
    }

    /**
     * The cards do not pay for this order after all.
     */
    public function drop(\WC_Order $order): void
    {
        if (self::paid($order) > 0) {
            self::apply($order, []);
            $order->save();
            $this->sync($order->get_id());
        }
    }

    /**
     * @param bool $gone The order is about to be deleted for good.
     */
    public function sync(int $orderId, bool $gone = false): void
    {
        try {
            $this->settle($orderId, $gone, false);
        } catch (LedgerBusy) {
            as_schedule_single_action(time() + MINUTE_IN_SECONDS, self::DUE_ACTION, [$orderId], 'fluko-rewards');
        }
    }

    private function settle(int $orderId, bool $gone, bool $new): void
    {
        $order = wc_get_order($orderId);

        if (! $order instanceof \WC_Order) {
            return;
        }

        $gone = $gone || $order->get_status() === 'trash';
        $taken = $this->cards->orderTotals($orderId, Cards::SPEND);

        // An order that never took from a card must not do it now. And
        // cleaning up old orders gives nothing back for paid ones.
        if (($taken === [] && ! $new) || ($gone && $order->get_date_paid() !== null)) {
            return;
        }

        $ids = array_values(array_unique([...array_keys($taken), ...array_column(self::parts($order), 'id')]));

        if ($ids === []) {
            return;
        }

        $moves = $this->cards->locked($ids, function () use ($orderId, $gone, $new, $ids): array {
            // Read again under the lock: another request may have refunded
            // more in the meantime.
            Refunds::forget($orderId);
            $order = wc_get_order($orderId);

            if (! $order instanceof \WC_Order) {
                return [];
            }

            $wanted = $gone ? [] : self::wanted($order);
            $taken = $this->cards->orderTotals($orderId, Cards::SPEND);
            $moves = [];

            foreach ($ids as $id) {
                $move = -($wanted[$id] ?? 0) - ($taken[$id] ?? 0);
                $card = $this->cards->get($id);

                if ($move === 0 || $card === null) {
                    continue;
                }

                if ($new && $move < 0 && ($card['blocked'] || $card['balance'] < -$move)) {
                    throw new NotEnoughOnCard('The card holds less than the order needs.');
                }

                $this->cards->post($id, Cards::SPEND, $move, $orderId);
                $moves[$id] = $move;
            }

            return $moves;
        });

        $this->note($order, $moves, $gone);
    }

    /**
     * What the order should hold from each card now.
     *
     * @return array<int, int>
     */
    private static function wanted(\WC_Order $order): array
    {
        if (in_array($order->get_status(), self::GIVES_BACK, true)) {
            return [];
        }

        $back = self::paid($order) - self::refundable($order);
        $wanted = [];

        // The card that was added last gets its money back first.
        foreach (array_reverse(self::parts($order)) as $part) {
            $returned = min($back, $part['amount']);
            $back -= $returned;
            $wanted[$part['id']] = $part['amount'] - $returned;
        }

        return $wanted;
    }

    /**
     * @param array<int, int> $moves
     */
    private function note(\WC_Order $order, array $moves, bool $gone): void
    {
        foreach ($gone ? [] : $moves as $id => $move) {
            $card = $this->cards->get($id);

            if ($card === null) {
                continue;
            }

            $order->add_order_note(sprintf(
                $move < 0
                    /* translators: 1: end of the card code, 2: sum. */
                    ? __('Paid with gift card %1$s: %2$s', 'fluko-rewards-for-woocommerce')
                    /* translators: 1: end of the card code, 2: sum. */
                    : __('Returned to gift card %1$s: %2$s', 'fluko-rewards-for-woocommerce'),
                CardCode::mask($card['code']),
                Money::text(abs($move), $card['currency']),
            ));
        }
    }

    /**
     * WooCommerce has just added everything up from the lines, for example
     * after the shop has changed the order.
     */
    private function subtract(mixed $withTaxes, mixed $order): void
    {
        if (! $order instanceof \WC_Order || self::parts($order) === []) {
            return;
        }

        $total = Amount::fromDecimal((float) $order->get_total('edit'));
        $left = $total;
        $parts = [];

        foreach (self::parts($order) as $part) {
            // The order got cheaper than the cards have paid.
            $amount = min($part['amount'], $left);
            $left -= $amount;

            if ($amount > 0) {
                $parts[] = ['amount' => $amount] + $part;
            }
        }

        if (array_sum(array_column($parts, 'amount')) !== self::paid($order)) {
            self::write($order, $parts);
            $this->changed[$order->get_id()] = true;
        }

        $order->set_total((string) round($left / Amount::SCALE, wc_get_price_decimals()));
    }

    /**
     * @param array<string, array<string, mixed>> $rows
     *
     * @return array<string, array<string, mixed>>
     */
    private function addRows(array $rows, \WC_Abstract_Order $order): array
    {
        if (! $order instanceof \WC_Order || self::parts($order) === []) {
            return $rows;
        }

        $cards = [];

        foreach (self::parts($order) as $part) {
            $cards['fluko_rewards_card_' . $part['id']] = [
                'type' => 'fluko_rewards_card',
                'label' => esc_html(self::label($part['mask'])) . ':',
                'value' => '-' . wc_price($part['amount'] / Amount::SCALE, ['currency' => $order->get_currency()]),
            ];
        }

        foreach ($order->get_refunds() as $number => $refund) {
            $back = self::back($refund);

            if ($back > 0) {
                if ((float) $refund->get_amount() === 0.0) {
                    unset($rows['refund_' . $number]);
                }

                $cards['fluko_rewards_back_' . $number] = [
                    'type' => 'fluko_rewards_back',
                    'label' => esc_html__('Returned to the gift card', 'fluko-rewards-for-woocommerce') . ':',
                    'value' => wc_price($back / Amount::SCALE, ['currency' => $order->get_currency()]),
                ];
            }
        }

        $at = array_search('order_total', array_keys($rows), true);
        $at = $at === false ? count($rows) : $at;

        return array_slice($rows, 0, $at, true) + $cards + array_slice($rows, $at, null, true);
    }

    public static function label(string $mask): string
    {
        /* translators: %s: end of the card code. */
        return sprintf(__('Gift card %s', 'fluko-rewards-for-woocommerce'), $mask);
    }

    private function showInAdmin(int $orderId): void
    {
        $order = wc_get_order($orderId);

        if (! $order instanceof \WC_Order) {
            return;
        }

        foreach (self::parts($order) as $part) {
            printf(
                '<tr><td class="label">%s:</td><td width="1%%"></td><td class="total">%s</td></tr>',
                esc_html(self::label($part['mask'])),
                wp_kses_post(wc_price(-$part['amount'] / Amount::SCALE, ['currency' => $order->get_currency()])),
            );
        }
    }

    private function explainRefund(int $orderId): void
    {
        $order = wc_get_order($orderId);

        if (! $order instanceof \WC_Order || self::parts($order) === [] || in_array($order->get_status(), self::GIVES_BACK, true)) {
            return;
        }

        $left = self::refundable($order);

        if ($left > 0) {
            printf(
                '<tr><td class="label">%s:</td><td width="1%%"></td><td class="total">%s</td></tr><tr><td colspan="3"><span class="description">%s</span></td></tr>',
                esc_html__('Can go back to the gift card', 'fluko-rewards-for-woocommerce'),
                wp_kses_post(wc_price($left / Amount::SCALE, ['currency' => $order->get_currency()])),
                esc_html__('Refund the full price of the returned products. Money goes back first, the rest returns to the card.', 'fluko-rewards-for-woocommerce'),
            );
        }
    }
}
