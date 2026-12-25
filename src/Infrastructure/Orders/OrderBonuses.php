<?php

declare(strict_types=1);

namespace Fluko\Rewards\Infrastructure\Orders;

use Fluko\Rewards\Admin\Settings;
use Fluko\Rewards\Domain\Amount;
use Fluko\Rewards\Domain\NotEnoughBonuses;
use Fluko\Rewards\Domain\RefundShare;
use Fluko\Rewards\Infrastructure\Cart\CartBonuses;
use Fluko\Rewards\Infrastructure\Ledger\Ledger;
use Fluko\Rewards\Infrastructure\Ledger\LedgerBusy;
use Fluko\Rewards\Kernel\Hooks;
use Fluko\Rewards\Kernel\Module;

defined('ABSPATH') || exit;

/**
 * Keeps the journal in line with the orders.
 *
 * Every order line remembers how many bonuses it brings and how many were
 * spent on it. Whatever happens to the order, the plugin works out what the
 * journal should hold now and writes the difference. A repeated status
 * change, a second refund hook or an order moved back and forth therefore
 * never counts twice.
 */
final class OrderBonuses implements Module
{
    public const EARN_META = '_fluko_rewards_earn';
    public const SPEND_META = '_fluko_rewards_spend';
    public const DUE_ACTION = 'fluko_rewards_order_due';

    private const NOT_FINISHED = ['auto-draft', 'checkout-draft', 'pending', 'on-hold', 'processing', 'failed', 'cancelled', 'refunded'];
    private const GIVES_BACK = ['auto-draft', 'checkout-draft', 'cancelled', 'refunded'];

    private const PENDING_ORDERS = 50;

    /** @var array<int, true> Orders whose discount is being removed. */
    private array $changed = [];

    public function __construct(
        private readonly Hooks $hooks,
        private readonly Ledger $ledger,
    ) {}

    public function register(): void
    {
        $this->hooks->filter('woocommerce_hidden_order_itemmeta', static fn(mixed $hidden): array => [...(array) $hidden, self::EARN_META, self::SPEND_META]);
        $this->hooks->action('woocommerce_order_status_changed', $this->sync(...));
        $this->hooks->action('woocommerce_order_refunded', $this->sync(...));
        $this->hooks->action('woocommerce_refund_deleted', fn(int $refundId, int $orderId) => $this->sync($orderId), 10, 2);
        $this->hooks->action(self::DUE_ACTION, $this->sync(...));

        // The second set is for shops that keep orders as posts.
        foreach (['woocommerce_trash_order', 'woocommerce_untrash_order', 'trashed_post', 'untrashed_post'] as $hook) {
            $this->hooks->action($hook, $this->sync(...));
        }

        foreach (['woocommerce_before_delete_order', 'before_delete_post'] as $hook) {
            $this->hooks->action($hook, fn(int $orderId) => $this->sync($orderId, true));
        }

        // The shop removes the discount: the items go first, the order is saved after.
        $this->hooks->action('woocommerce_before_delete_order_item', $this->noteRemoval(...));
        $this->hooks->action('woocommerce_after_order_object_save', function (\WC_Abstract_Order $order): void {
            if (isset($this->changed[$order->get_id()])) {
                unset($this->changed[$order->get_id()]);
                $this->sync($order->get_id());
            }
        });
    }

    /**
     * Takes the bonuses of a new order before it is paid.
     *
     * @throws NotEnoughBonuses When another order was faster.
     */
    public function take(\WC_Order $order): void
    {
        $userId = $order->get_customer_id();
        $wanted = $this->spent($order);

        if ($wanted === 0 && ! $this->ledger->has($order->get_id(), Ledger::SPEND)) {
            return;
        }

        if ($userId === 0) {
            throw new NotEnoughBonuses('A guest has no bonuses.');
        }

        $this->ledger->locked($userId, function () use ($order, $userId, $wanted): void {
            // The customer may come back to the same unpaid order with
            // another cart, so only the difference is taken.
            $missing = $wanted + $this->ledger->orderTotal($order->get_id(), Ledger::SPEND);

            if ($missing > 0 && $missing > $this->ledger->balance($userId)) {
                throw new NotEnoughBonuses('The account holds less than the order spends.');
            }

            $this->ledger->post($userId, Ledger::SPEND, -$missing, $order->get_id());
        });
    }

    /**
     * Orders of a customer that still have to bring bonuses, newest first.
     * An unpaid or failed order promises nothing.
     *
     * @return list<array{order: \WC_Order, amount: int, due: int|null}> No due time until the order is completed.
     */
    public function pending(int $userId): array
    {
        if ($userId === 0) {
            return [];
        }

        $open = array_values(array_diff(self::statuses(), [...self::GIVES_BACK, 'pending', 'failed', 'completed']));
        $wait = DAY_IN_SECONDS * (int) Settings::all()['delay'];
        $query = ['type' => 'shop_order', 'customer_id' => $userId, 'limit' => self::PENDING_ORDERS, 'orderby' => 'date', 'order' => 'DESC'];
        $orders = [
            // A day more: the scheduled task may run late.
            ...(array) wc_get_orders($query + ['status' => ['completed'], 'date_completed' => '>' . (time() - $wait - DAY_IN_SECONDS)]),
            ...(array) wc_get_orders($query + ['status' => $open]),
        ];
        $pending = [];

        foreach ($orders as $order) {
            if (! $order instanceof \WC_Order) {
                continue;
            }

            $summary = $this->summary($order);

            if ($summary['pending'] > 0) {
                $pending[] = ['order' => $order, 'amount' => $summary['pending'], 'due' => $summary['due']];
            }
        }

        usort($pending, static fn(array $a, array $b): int => $b['order']->get_id() <=> $a['order']->get_id());

        return $pending;
    }

    /**
     * What an order means for the account of its customer right now.
     *
     * @return array{user: int, earned: int, pending: int, due: int|null, spent: int, returned: bool} No due time until the order is completed.
     */
    public function summary(\WC_Order $order): array
    {
        $id = $order->get_id();
        $user = $this->ledger->orderUser($id);
        $earned = $this->ledger->orderTotal($id, Ledger::EARN);
        $spent = -$this->ledger->orderTotal($id, Ledger::SPEND);
        $completed = self::finished($order) ? $order->get_date_completed() : null;
        $lost = in_array($order->get_status(), [...self::GIVES_BACK, 'pending', 'failed', 'trash'], true);

        return [
            'user' => $user > 0 ? $user : $order->get_customer_id(),
            'earned' => $earned,
            'pending' => $lost ? 0 : max(0, $this->total($order, self::EARN_META) - $earned),
            'due' => $completed === null ? null : $completed->getTimestamp() + DAY_IN_SECONDS * (int) Settings::all()['delay'],
            'spent' => $spent,
            'returned' => $spent === 0 && $this->ledger->has($id, Ledger::SPEND),
        ];
    }

    /**
     * Brings the journal in line with the order as it is now.
     *
     * @param bool $gone The order is about to be deleted for good.
     */
    public function sync(int $orderId, bool $gone = false): void
    {
        try {
            $this->correct($orderId, $gone);
        } catch (LedgerBusy) {
            as_schedule_single_action(time() + MINUTE_IN_SECONDS, self::DUE_ACTION, [$orderId], 'fluko-rewards');
        }
    }

    /**
     * Whether the customer has received the order.
     */
    public static function finished(\WC_Order $order): bool
    {
        return $order->get_date_completed() !== null && ! in_array($order->get_status(), self::NOT_FINISHED, true);
    }

    /**
     * Statuses a received order may have. Shops add their own after
     * "completed", for example for delivered orders.
     *
     * @return list<string>
     */
    public static function finishedStatuses(): array
    {
        return array_values(array_diff(self::statuses(), self::NOT_FINISHED));
    }

    /**
     * @return list<string>
     */
    private static function statuses(): array
    {
        return array_map(static fn(string $status): string => (string) preg_replace('/^wc-/', '', $status), array_keys(wc_get_order_statuses()));
    }

    private function noteRemoval(int $itemId): void
    {
        $item = \WC_Order_Factory::get_order_item($itemId);

        if ($item instanceof \WC_Order_Item_Coupon && $item->get_code() === CartBonuses::CODE) {
            $this->changed[$item->get_order_id()] = true;
        }
    }

    private function correct(int $orderId, bool $gone): void
    {
        $order = wc_get_order($orderId);

        // A subscription looks like an order, but its payments have their own.
        if (! $order instanceof \WC_Order || $order->get_type() !== 'shop_order') {
            return;
        }

        $gone = $gone || $order->get_status() === 'trash';

        // Cleaning up old orders takes nothing from the customers who paid.
        if ($gone && $order->get_date_paid() !== null) {
            return;
        }

        $userId = $this->ledger->orderUser($orderId);
        $userId = $userId > 0 ? $userId : $order->get_customer_id();

        if ($userId === 0) {
            return;
        }

        $this->ledger->locked($userId, function () use ($orderId, $userId, $gone): void {
            // Read again under the lock: another request may have refunded
            // more in the meantime.
            Refunds::forget($orderId);
            $order = wc_get_order($orderId);

            if (! $order instanceof \WC_Order) {
                return;
            }

            $earn = $gone ? 0 : $this->earned($order);
            // An order that never took its bonuses must not take them now.
            $spend = ! $gone && $this->ledger->has($orderId, Ledger::SPEND) ? -$this->spent($order) : 0;

            // First what comes back, then what has to be taken.
            $this->ledger->post($userId, Ledger::SPEND, $spend - $this->ledger->orderTotal($orderId, Ledger::SPEND), $orderId);
            $this->ledger->settle($userId, Ledger::EARN, $earn, $orderId);
        });
    }

    /**
     * What the order should have brought by now.
     */
    private function earned(\WC_Order $order): int
    {
        $completed = $order->get_date_completed();

        if ($completed === null || ! self::finished($order)) {
            return 0;
        }

        $due = $completed->getTimestamp() + DAY_IN_SECONDS * (int) Settings::all()['delay'];

        if ($due > time()) {
            if (as_next_scheduled_action(self::DUE_ACTION, [$order->get_id()], 'fluko-rewards') === false) {
                as_schedule_single_action($due, self::DUE_ACTION, [$order->get_id()], 'fluko-rewards');
            }

            // Bonuses already given stay when the owner makes the wait longer.
            return min($this->total($order, self::EARN_META), $this->ledger->orderTotal($order->get_id(), Ledger::EARN));
        }

        return $this->total($order, self::EARN_META);
    }

    /**
     * What the order should hold from the account now.
     */
    private function spent(\WC_Order $order): int
    {
        // Without the discount line the customer pays the full price, for
        // example after the shop has removed it from the order.
        if (in_array($order->get_status(), self::GIVES_BACK, true) || ! in_array(CartBonuses::CODE, $order->get_coupon_codes(), true)) {
            return 0;
        }

        return $this->total($order, self::SPEND_META);
    }

    /**
     * Adds up a line amount over the order without its refunded part.
     */
    private function total(\WC_Order $order, string $meta): int
    {
        $refunds = Refunds::of($order);
        $units = 0;

        foreach ($order->get_items() as $item) {
            if ($item instanceof \WC_Order_Item_Product) {
                $units += RefundShare::keep(Amount::fromDecimal((string) $item->get_meta($meta)), $refunds->share($item), wc_get_price_decimals());
            }
        }

        return $units;
    }
}
