<?php

declare(strict_types=1);

namespace Fluko\Rewards\Infrastructure\Ledger;

defined('ABSPATH') || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the shop must see the balances of this moment.

/**
 * All accounts at once, for the shop.
 */
final class Accounts
{
    /**
     * The largest balances first: they are what the shop owes.
     *
     * @return list<int> Customer ids.
     */
    public function page(int $limit, int $offset): array
    {
        global $wpdb;

        return array_values(array_map('intval', $wpdb->get_col($wpdb->prepare(
            'SELECT a.user_id FROM %i a INNER JOIN %i u ON u.ID = a.user_id ORDER BY a.balance DESC, a.user_id DESC LIMIT %d OFFSET %d',
            Ledger::accountsTable(),
            $wpdb->users,
            $limit,
            $offset,
        ))));
    }

    /**
     * Everybody with something on the balance, in the order of ids.
     *
     * @return list<array{user: int, balance: int}>
     */
    public function after(int $userId, int $limit): array
    {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT a.user_id, a.balance FROM %i a INNER JOIN %i u ON u.ID = a.user_id WHERE a.user_id > %d AND a.balance <> 0 ORDER BY a.user_id LIMIT %d',
            Ledger::accountsTable(),
            $wpdb->users,
            $userId,
            $limit,
        ), ARRAY_A);

        return array_map(static fn(array $row): array => ['user' => (int) $row['user_id'], 'balance' => (int) $row['balance']], is_array($rows) ? array_values($rows) : []);
    }

    /**
     * @return list<int> Accounts whose user no longer exists.
     */
    public function withoutUser(int $limit): array
    {
        global $wpdb;

        return array_values(array_map('intval', $wpdb->get_col($wpdb->prepare(
            'SELECT a.user_id FROM %i a LEFT JOIN %i u ON u.ID = a.user_id WHERE u.ID IS NULL ORDER BY a.user_id LIMIT %d',
            Ledger::accountsTable(),
            $wpdb->users,
            $limit,
        ))));
    }

    /**
     * @return array{count: int, sum: int} Accounts and what customers can still spend.
     */
    public function totals(): array
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT COUNT(*) AS accounts, SUM(CASE WHEN a.balance > 0 THEN a.balance ELSE 0 END) AS units FROM %i a INNER JOIN %i u ON u.ID = a.user_id',
            Ledger::accountsTable(),
            $wpdb->users,
        ), ARRAY_A);

        return ['count' => (int) ($row['accounts'] ?? 0), 'sum' => (int) ($row['units'] ?? 0)];
    }

    /**
     * Balance and time of the last change. Customers without an account are
     * left out.
     *
     * @param list<int> $userIds
     *
     * @return array<int, array{balance: int, time: int}>
     */
    public function details(array $userIds): array
    {
        global $wpdb;

        if ($userIds === []) {
            return [];
        }

        $found = [];
        $marks = implode(',', array_fill(0, count($userIds), '%d'));
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- $marks holds placeholders only, one for each id.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT a.user_id, a.balance, (SELECT MAX(j.created_at) FROM %i j WHERE j.user_id = a.user_id) AS changed FROM %i a WHERE a.user_id IN ({$marks})",
            Ledger::journalTable(),
            Ledger::accountsTable(),
            ...$userIds,
        ), ARRAY_A);
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders

        foreach (is_array($rows) ? $rows : [] as $row) {
            $found[(int) $row['user_id']] = [
                'balance' => (int) $row['balance'],
                'time' => $row['changed'] === null ? 0 : (int) strtotime($row['changed'] . ' UTC'),
            ];
        }

        return $found;
    }

    /**
     * Finds customers by name, login or e-mail, and by the number of their
     * order. Those who have no bonuses yet are found too.
     *
     * @return list<int>
     */
    public function search(string $term, int $limit): array
    {
        $store = \WC_Data_Store::load('customer');
        $ids = is_callable([$store, 'search_customers']) ? (array) $store->search_customers($term, $limit) : [];
        $number = ltrim($term, '#');

        if (ctype_digit($number)) {
            $order = wc_get_order((int) $number);

            if ($order instanceof \WC_Order && $order->get_customer_id() > 0) {
                array_unshift($ids, $order->get_customer_id());
            }
        }

        return array_slice(array_values(array_unique(array_filter(array_map('intval', $ids)))), 0, $limit);
    }
}
