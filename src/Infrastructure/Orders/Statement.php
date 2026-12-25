<?php

declare(strict_types=1);

namespace Fluko\Rewards\Infrastructure\Orders;

use Fluko\Rewards\Admin\Settings;
use Fluko\Rewards\Infrastructure\Ledger\Ledger;

defined('ABSPATH') || exit;

/**
 * An account in words. The customer and the shop read the same reasons, so
 * both talk about the same thing.
 */
final class Statement
{
    public function __construct(
        private readonly Ledger $ledger,
        private readonly OrderBonuses $orders,
    ) {}

    /**
     * @return list<array{time: int, text: string, order: \WC_Order|null, amount: int, author: int, manual: bool}>
     */
    public function history(int $userId, int $limit, int $offset): array
    {
        return array_map(self::line(...), $this->ledger->rows($userId, $limit, $offset));
    }

    /**
     * @return list<array{order: \WC_Order, amount: int, when: string}>
     */
    public function pending(int $userId): array
    {
        return array_map(static fn(array $row): array => [
            'order' => $row['order'],
            'amount' => $row['amount'],
            'when' => self::when($row['due']),
        ], $this->orders->pending($userId));
    }

    /**
     * @param int|null $due Null while the order is not completed.
     */
    public static function when(?int $due): string
    {
        if ($due !== null) {
            return self::date($due);
        }

        $delay = (int) Settings::all()['delay'];

        return $delay === 0
            ? __('When the order is completed', 'fluko-rewards-for-woocommerce')
            /* translators: %d: number of days. */
            : sprintf(_n('%d day after the order is completed', '%d days after the order is completed', $delay, 'fluko-rewards-for-woocommerce'), $delay);
    }

    public static function date(int $time): string
    {
        return (string) wp_date(wc_date_format(), $time);
    }

    /**
     * The last day a sum can be used.
     *
     * @param int $expires The first moment it cannot.
     */
    public static function lastDay(int $expires): string
    {
        return self::date($expires - 1);
    }

    public static function forOrder(string $number): string
    {
        /* translators: %s: order number. */
        return sprintf(__('For order #%s', 'fluko-rewards-for-woocommerce'), $number);
    }

    /**
     * Why the balance has changed.
     *
     * @param array{id: int, user_id: int, kind: string, amount: int, order_id: int, product_id: int, time: int, note: string, author: int, expires: int|null, source: int} $row
     */
    public static function reason(array $row, ?\WC_Order $order = null): string
    {
        $order ??= $row['order_id'] > 0 ? wc_get_order($row['order_id']) : null;
        $number = $order instanceof \WC_Order ? $order->get_order_number() : (string) $row['order_id'];
        $plus = $row['amount'] > 0;

        return match (true) {
            $row['kind'] === Ledger::EARN && $plus => self::forOrder($number),
            /* translators: %s: order number. */
            $row['kind'] === Ledger::EARN => sprintf(__('Taken back after a return or a change in order #%s', 'fluko-rewards-for-woocommerce'), $number),
            /* translators: %s: order number. */
            $row['kind'] === Ledger::SPEND && $plus => sprintf(__('Given back from order #%s', 'fluko-rewards-for-woocommerce'), $number),
            /* translators: %s: order number. */
            $row['kind'] === Ledger::SPEND => sprintf(__('Used on order #%s', 'fluko-rewards-for-woocommerce'), $number),
            $row['kind'] === Ledger::REGISTER => __('For a new account', 'fluko-rewards-for-woocommerce'),
            /* translators: %s: product name. */
            $row['kind'] === Ledger::REVIEW && $plus => sprintf(__('For a review of %s', 'fluko-rewards-for-woocommerce'), $row['note']),
            /* translators: %s: product name. */
            $row['kind'] === Ledger::REVIEW => sprintf(__('Taken back, the review of %s is no longer published', 'fluko-rewards-for-woocommerce'), $row['note']),
            $row['kind'] === Ledger::EXPIRE && $plus => __('Correction: this part had already expired', 'fluko-rewards-for-woocommerce'),
            /* translators: %s: order number. */
            $row['kind'] === Ledger::EXPIRE && $row['order_id'] > 0 => sprintf(__('Expired, from order #%s', 'fluko-rewards-for-woocommerce'), $number),
            $row['kind'] === Ledger::EXPIRE => __('Expired', 'fluko-rewards-for-woocommerce'),
            $row['note'] !== '' => $row['note'],
            $plus => __('Added by the store', 'fluko-rewards-for-woocommerce'),
            default => __('Taken off by the store', 'fluko-rewards-for-woocommerce'),
        };
    }

    /**
     * @param array{id: int, user_id: int, kind: string, amount: int, order_id: int, product_id: int, time: int, note: string, author: int, expires: int|null, source: int} $row
     *
     * @return array{time: int, text: string, order: \WC_Order|null, amount: int, author: int, manual: bool}
     */
    private static function line(array $row): array
    {
        $order = $row['order_id'] > 0 ? wc_get_order($row['order_id']) : null;
        $order = $order instanceof \WC_Order ? $order : null;

        return [
            'time' => $row['time'],
            'text' => self::reason($row, $order),
            'order' => $order,
            'amount' => $row['amount'],
            'author' => $row['author'],
            'manual' => in_array($row['kind'], [Ledger::MANUAL, Ledger::IMPORT], true),
        ];
    }
}
