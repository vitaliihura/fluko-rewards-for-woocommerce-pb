<?php

declare(strict_types=1);

namespace Fluko\Rewards\Infrastructure\Cards;

use Fluko\Rewards\Domain\CardCode;
use Fluko\Rewards\Infrastructure\Ledger\Transaction;

defined('ABSPATH') || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a balance must be read and written past every cache.

/**
 * Gift cards and the journal behind them. The same rules as for the accounts
 * of customers: a journal row is never changed, the balance is the sum of
 * the rows and is written together with them.
 *
 * @phpstan-type Card array{id: int, code: string, balance: int, currency: string, order_id: int, item_id: int, recipient: string, sender: string, message: string, blocked: bool, time: int}
 */
final class Cards
{
    public const ISSUE = 'issue';
    public const SPEND = 'spend';

    public static function table(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'fluko_rewards_cards';
    }

    public static function journalTable(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'fluko_rewards_card_journal';
    }

    public static function createTables(): void
    {
        global $wpdb;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $collate = $wpdb->get_charset_collate();

        dbDelta('CREATE TABLE ' . self::table() . " (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            code varchar(32) NOT NULL,
            balance bigint(20) NOT NULL DEFAULT 0,
            currency varchar(10) NOT NULL,
            order_id bigint(20) unsigned NOT NULL,
            item_id bigint(20) unsigned NOT NULL,
            number int(10) unsigned NOT NULL,
            recipient varchar(190) NOT NULL DEFAULT '',
            sender varchar(190) NOT NULL DEFAULT '',
            message text NOT NULL,
            blocked tinyint(1) NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY code (code),
            UNIQUE KEY piece (item_id,number),
            KEY order_id (order_id)
        ) ENGINE=InnoDB {$collate};");
        dbDelta('CREATE TABLE ' . self::journalTable() . " (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            card_id bigint(20) unsigned NOT NULL,
            kind varchar(20) NOT NULL,
            amount bigint(20) NOT NULL,
            order_id bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY card_id (card_id,id),
            KEY order_id (order_id,kind)
        ) ENGINE=InnoDB {$collate};");

        foreach ([self::table(), self::journalTable()] as $table) {
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
                throw new \RuntimeException('Could not create the table ' . esc_html($table));
            }
        }
    }

    /**
     * One card for one bought piece. A second call for the same piece does
     * nothing, also when both run at the same time.
     *
     * @return int The new card, zero when it exists already.
     */
    public function issue(int $orderId, int $itemId, int $number, int $amount, string $currency, string $recipient, string $sender, string $message): int
    {
        return Transaction::run(function () use ($orderId, $itemId, $number, $amount, $currency, $recipient, $sender, $message): int {
            global $wpdb;

            $added = Transaction::write(
                'INSERT IGNORE INTO %i (code, currency, order_id, item_id, number, recipient, sender, message, created_at) VALUES (%s, %s, %d, %d, %d, %s, %s, %s, %s)',
                self::table(),
                CardCode::create(),
                $currency,
                $orderId,
                $itemId,
                $number,
                $recipient,
                $sender,
                $message,
                gmdate('Y-m-d H:i:s'),
            );

            if ($added === 0) {
                return 0;
            }

            $id = (int) $wpdb->insert_id;
            $this->post($id, self::ISSUE, $amount, $orderId);

            return $id;
        });
    }

    /**
     * Runs the callback while nobody else can touch these cards.
     *
     * @template T
     *
     * @param list<int>     $ids
     * @param callable(): T $callback
     *
     * @return T
     */
    public function locked(array $ids, callable $callback): mixed
    {
        // Always in the same order, so two orders with the same two cards
        // cannot wait for each other.
        sort($ids);

        return Transaction::run(function () use ($ids, $callback): mixed {
            foreach ($ids as $id) {
                Transaction::write('UPDATE %i SET balance = balance WHERE id = %d', self::table(), $id);
            }

            return $callback();
        });
    }

    /**
     * Call it inside locked() only.
     */
    public function post(int $cardId, string $kind, int $amount, int $orderId): void
    {
        if ($amount === 0) {
            return;
        }

        Transaction::write(
            'INSERT INTO %i (card_id, kind, amount, order_id, created_at) VALUES (%d, %s, %d, %d, %s)',
            self::journalTable(),
            $cardId,
            $kind,
            $amount,
            $orderId,
            gmdate('Y-m-d H:i:s'),
        );
        Transaction::write('UPDATE %i SET balance = balance + %d WHERE id = %d', self::table(), $amount, $cardId);
    }

    /**
     * What the journal adds up to. The balance must be the same.
     */
    public function historySum(int $id): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare('SELECT SUM(amount) FROM %i WHERE card_id = %d', self::journalTable(), $id));
    }

    /**
     * Sets the balance to what the journal adds up to, only when the shop
     * asks for it.
     */
    public function restore(int $id): void
    {
        $this->locked([$id], fn(): int => Transaction::write('UPDATE %i SET balance = %d WHERE id = %d', self::table(), $this->historySum($id), $id));
    }

    /**
     * @return Card|null
     */
    public function get(int $id): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %d', self::table(), $id), ARRAY_A);

        return is_array($row) ? self::card($row) : null;
    }

    /**
     * @return Card|null
     */
    public function find(string $code): ?array
    {
        global $wpdb;

        $row = $code === '' ? null : $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE code = %s', self::table(), $code), ARRAY_A);

        return is_array($row) ? self::card($row) : null;
    }

    /**
     * Cards bought with an order, or with one line of it.
     *
     * @return list<Card>
     */
    public function bought(int $orderId, int $itemId = 0): array
    {
        global $wpdb;

        return self::cards($wpdb->get_results($wpdb->prepare(
            'SELECT * FROM %i WHERE order_id = %d AND (%d = 0 OR item_id = %d) ORDER BY id',
            self::table(),
            $orderId,
            $itemId,
            $itemId,
        ), ARRAY_A));
    }

    /**
     * What an order has moved on its cards.
     *
     * @return array<int, int> Sums by card.
     */
    public function orderTotals(int $orderId, string $kind): array
    {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT card_id, SUM(amount) AS total FROM %i WHERE order_id = %d AND kind = %s GROUP BY card_id',
            self::journalTable(),
            $orderId,
            $kind,
        ), ARRAY_A);

        return array_map('intval', array_column(is_array($rows) ? $rows : [], 'total', 'card_id'));
    }

    /**
     * @return list<array{kind: string, amount: int, order_id: int, time: int}> Newest first.
     */
    public function history(int $cardId, int $limit): array
    {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE card_id = %d ORDER BY id DESC LIMIT %d', self::journalTable(), $cardId, $limit), ARRAY_A);

        return array_map(static fn(array $row): array => [
            'kind' => (string) $row['kind'],
            'amount' => (int) $row['amount'],
            'order_id' => (int) $row['order_id'],
            'time' => (int) strtotime($row['created_at'] . ' UTC'),
        ], is_array($rows) ? array_values($rows) : []);
    }

    /**
     * @return list<Card> Newest first.
     */
    public function page(int $limit, int $offset): array
    {
        global $wpdb;

        return self::cards($wpdb->get_results($wpdb->prepare('SELECT * FROM %i ORDER BY id DESC LIMIT %d OFFSET %d', self::table(), $limit, $offset), ARRAY_A));
    }

    /**
     * By the email of the recipient, the order, the whole code or its end.
     *
     * @return list<Card>
     */
    public function search(string $term, int $limit): array
    {
        global $wpdb;

        $code = CardCode::read($term);
        $number = ltrim($term, '#');

        return self::cards($wpdb->get_results($wpdb->prepare(
            'SELECT * FROM %i WHERE recipient LIKE %s OR order_id = %d OR (%d >= 4 AND code LIKE %s) ORDER BY id DESC LIMIT %d',
            self::table(),
            '%' . $wpdb->esc_like($term) . '%',
            ctype_digit($number) ? (int) $number : 0,
            strlen($code),
            '%' . $wpdb->esc_like($code),
            $limit,
        ), ARRAY_A));
    }

    /**
     * @return array{count: int, sums: array<string, int>} What can still be spent, by currency.
     */
    public function totals(): array
    {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT currency, COUNT(*) AS cards, SUM(CASE WHEN balance > 0 AND blocked = 0 THEN balance ELSE 0 END) AS total FROM %i GROUP BY currency',
            self::table(),
        ), ARRAY_A);
        $rows = is_array($rows) ? $rows : [];

        return [
            'count' => array_sum(array_map('intval', array_column($rows, 'cards'))),
            'sums' => array_map('intval', array_column($rows, 'total', 'currency')),
        ];
    }

    public function block(int $id, bool $blocked): void
    {
        Transaction::write('UPDATE %i SET blocked = %d WHERE id = %d', self::table(), $blocked ? 1 : 0, $id);
    }

    public function sendTo(int $id, string $email): void
    {
        Transaction::write('UPDATE %i SET recipient = %s WHERE id = %d', self::table(), $email, $id);
    }

    /**
     * @return list<Card>
     */
    public function sentTo(string $email, int $limit, int $offset): array
    {
        global $wpdb;

        return $email === '' ? [] : self::cards($wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE recipient = %s ORDER BY id LIMIT %d OFFSET %d', self::table(), $email, $limit, $offset), ARRAY_A));
    }

    /**
     * Removes the names and the message, the card itself keeps working.
     */
    public function forget(int $id, bool $recipient): void
    {
        Transaction::write("UPDATE %i SET sender = '', message = '', recipient = CASE WHEN %d = 1 THEN '' ELSE recipient END WHERE id = %d", self::table(), $recipient ? 1 : 0, $id);
    }

    /**
     * @return list<Card>
     */
    private static function cards(mixed $rows): array
    {
        return array_map(self::card(...), is_array($rows) ? array_values($rows) : []);
    }

    /**
     * @param array<string, string> $row
     *
     * @return Card
     */
    private static function card(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'code' => $row['code'],
            'balance' => (int) $row['balance'],
            'currency' => $row['currency'],
            'order_id' => (int) $row['order_id'],
            'item_id' => (int) $row['item_id'],
            'recipient' => $row['recipient'],
            'sender' => $row['sender'],
            'message' => $row['message'],
            'blocked' => $row['blocked'] === '1',
            'time' => (int) strtotime($row['created_at'] . ' UTC'),
        ];
    }
}
