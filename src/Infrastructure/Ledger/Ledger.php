<?php

declare(strict_types=1);

namespace Fluko\Rewards\Infrastructure\Ledger;

use Fluko\Rewards\Admin\Settings;
use Fluko\Rewards\Domain\Amount;
use Fluko\Rewards\Domain\Lot;
use Fluko\Rewards\Domain\Lots;
use Fluko\Rewards\Domain\Term;
use Fluko\Rewards\Extension\PublicHooks;

defined('ABSPATH') || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a balance must be read and written past every cache.

/**
 * Accounts and the journal behind them. A journal row is never changed or
 * removed, a correction is one more row. The balance is the sum of the rows
 * and is written together with them in one transaction.
 */
final class Ledger
{
    public const EARN = 'earn';
    public const SPEND = Lots::SPEND;
    public const MANUAL = Lots::MANUAL;
    public const REGISTER = 'register';
    public const REVIEW = 'review';
    public const EXPIRE = Lots::EXPIRE;
    /** From a file of the shop. */
    public const IMPORT = Lots::IMPORT;
    /** From fluko_rewards_change_balance(). */
    public const CODE = Lots::CODE;

    /** @var list<array{user: int, amount: int, kind: string, order: int, id: int}> Written but not committed yet. */
    private array $posted = [];

    public static function accountsTable(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'fluko_rewards_accounts';
    }

    public static function journalTable(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'fluko_rewards_journal';
    }

    public static function createTables(): void
    {
        global $wpdb;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $collate = $wpdb->get_charset_collate();

        dbDelta('CREATE TABLE ' . self::accountsTable() . " (
            user_id bigint(20) unsigned NOT NULL,
            balance bigint(20) NOT NULL DEFAULT 0,
            expires_at datetime NULL,
            reminded_until datetime NULL,
            PRIMARY KEY  (user_id),
            KEY balance (balance),
            KEY expires_at (expires_at)
        ) ENGINE=InnoDB {$collate};");
        dbDelta('CREATE TABLE ' . self::journalTable() . " (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            user_id bigint(20) unsigned NOT NULL,
            kind varchar(20) NOT NULL,
            amount bigint(20) NOT NULL,
            order_id bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            note varchar(190) NOT NULL DEFAULT '',
            author_id bigint(20) unsigned NOT NULL DEFAULT 0,
            product_id bigint(20) unsigned NOT NULL DEFAULT 0,
            expires_at datetime NULL,
            source_id bigint(20) unsigned NOT NULL DEFAULT 0,
            mark varchar(64) NOT NULL DEFAULT '',
            PRIMARY KEY  (id),
            KEY user_id (user_id,id),
            KEY order_id (order_id,kind)
        ) ENGINE=InnoDB {$collate};");

        foreach ([self::accountsTable(), self::journalTable()] as $table) {
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
                throw new \RuntimeException('Could not create the table ' . esc_html($table));
            }
        }
    }

    public function balance(int $userId): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare('SELECT balance FROM %i WHERE user_id = %d', self::accountsTable(), $userId));
    }

    /**
     * Runs the callback while nobody else can touch the account. Everything
     * the callback posts is kept or dropped as a whole.
     *
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    public function locked(int $userId, callable $callback): mixed
    {
        $result = Transaction::run(function () use ($userId, $callback): mixed {
            $this->begin();
            // Creates the account if needed and locks its row either way. It
            // comes first, so later reads see what the previous owner of the
            // lock has committed.
            Transaction::write('INSERT INTO %i (user_id, balance) VALUES (%d, 0) ON DUPLICATE KEY UPDATE balance = balance', self::accountsTable(), $userId);
            $result = $callback();

            if ($this->posted !== []) {
                $this->refresh($userId);
            }

            return $result;
        });
        $this->announce();

        return $result;
    }

    private function begin(): void
    {
        $this->posted = [];
    }

    /**
     * Call it inside locked() only.
     *
     * @param string $note      Why the shop has changed the balance by hand, or the name of the reviewed product.
     * @param int    $authorId  Who has changed it by hand.
     * @param int    $productId The reviewed product.
     * @param int    $sourceId  The credit that has expired.
     * @param string $mark      What tells a repeated change from a new one, see marked().
     */
    public function post(int $userId, string $kind, int $amount, int $orderId = 0, string $note = '', int $authorId = 0, int $productId = 0, int $sourceId = 0, string $mark = ''): void
    {
        if ($amount === 0) {
            return;
        }

        global $wpdb;

        $term = (int) Settings::all()['expiry'];
        // Bonuses that come back keep the dates they had, see Lots.
        $expires = $amount > 0 && $term > 0 && ! in_array($kind, [self::SPEND, self::EXPIRE], true)
            ? gmdate('Y-m-d H:i:s', Term::end(time(), $term, wp_timezone()))
            : '';

        Transaction::write(
            "INSERT INTO %i (user_id, kind, amount, order_id, created_at, note, author_id, product_id, source_id, mark, expires_at) VALUES (%d, %s, %d, %d, %s, %s, %d, %d, %d, %s, NULLIF(%s, ''))",
            self::journalTable(),
            $userId,
            $kind,
            $amount,
            $orderId,
            gmdate('Y-m-d H:i:s'),
            $note,
            $authorId,
            $productId,
            $sourceId,
            $mark,
            $expires,
        );
        $this->posted[] = ['user' => $userId, 'amount' => $amount, 'kind' => $kind, 'order' => $orderId, 'id' => (int) $wpdb->insert_id];
        Transaction::write('UPDATE %i SET balance = balance + %d WHERE user_id = %d', self::accountsTable(), $amount, $userId);
    }

    /**
     * Brings what an order or a review has given to the wanted sum. Call it
     * inside locked() only.
     *
     * Bonuses that have expired are gone already, so taking back their
     * credit must not take them for the second time.
     */
    public function settle(int $userId, string $kind, int $wanted, int $orderId = 0, int $productId = 0, string $note = ''): void
    {
        $given = $orderId > 0 ? $this->orderTotal($orderId, $kind) : $this->event($userId, $kind, $productId)['total'];

        if ($wanted < $given) {
            $expired = -($orderId > 0 ? $this->orderTotal($orderId, self::EXPIRE) : $this->event($userId, self::EXPIRE, $productId)['total']);
            // A smaller credit would have been used just the same, only less
            // of it would have expired.
            $still = max(0, min($expired, $wanted - ($given - $expired)));

            if ($expired > $still) {
                $this->post($userId, self::EXPIRE, $expired - $still, $orderId, $note, productId: $productId, sourceId: $this->lastExpired($userId, $orderId, $productId));
            }
        }

        $this->post($userId, $kind, $wanted - $given, $orderId, $note, productId: $productId);
    }

    private function lastExpired(int $userId, int $orderId, int $productId): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            'SELECT source_id FROM %i WHERE user_id = %d AND kind = %s AND order_id = %d AND product_id = %d AND amount < 0 ORDER BY id DESC LIMIT 1',
            self::journalTable(),
            $userId,
            self::EXPIRE,
            $orderId,
            $productId,
        ));
    }

    /**
     * What the balance consists of, the parts that expire first come first.
     *
     * @return list<Lot>
     */
    public function lots(int $userId): array
    {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE user_id = %d ORDER BY id', self::journalTable(), $userId), ARRAY_A);

        return Lots::of(
            array_map(self::entry(...), is_array($rows) ? array_values($rows) : []),
            static fn(int $time): int => Term::end($time, Term::GRACE_DAYS, wp_timezone()),
        );
    }

    /**
     * Writes down when the next part of the balance expires, so the daily
     * task finds the account. Call it inside locked() only.
     */
    public function refresh(int $userId): void
    {
        global $wpdb;

        $dated = $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE user_id = %d AND expires_at IS NOT NULL LIMIT 1', self::journalTable(), $userId));

        if ($dated === null) {
            return;
        }

        $next = ($this->lots($userId)[0] ?? null)?->expires;
        Transaction::write("UPDATE %i SET expires_at = NULLIF(%s, '') WHERE user_id = %d", self::accountsTable(), $next === null ? '' : gmdate('Y-m-d H:i:s', $next), $userId);
    }

    /**
     * Tells other code about the changes once they are final.
     */
    private function announce(): void
    {
        $posted = $this->posted;
        $this->posted = [];

        foreach ($posted as $row) {
            PublicHooks::action(PublicHooks::BALANCE_CHANGED, $row['user'], (float) ($row['amount'] / Amount::SCALE), $row['kind'], $row['order'], $row['id']);
        }
    }

    /**
     * What the journal holds for an order.
     */
    public function orderTotal(int $orderId, string $kind): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare('SELECT SUM(amount) FROM %i WHERE order_id = %d AND kind = %s', self::journalTable(), $orderId, $kind));
    }

    public function has(int $orderId, string $kind): bool
    {
        global $wpdb;

        return $wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE order_id = %d AND kind = %s LIMIT 1', self::journalTable(), $orderId, $kind)) !== null;
    }

    /**
     * What an account got for something other than an order.
     *
     * @return array{first: int, total: int} The sum of the first time, zero if there was none, and what is left of it now.
     */
    public function event(int $userId, string $kind, int $productId = 0): array
    {
        global $wpdb;

        $amounts = array_map('intval', $wpdb->get_col($wpdb->prepare(
            'SELECT amount FROM %i WHERE user_id = %d AND kind = %s AND product_id = %d ORDER BY id',
            self::journalTable(),
            $userId,
            $kind,
            $productId,
        )));

        return ['first' => $amounts[0] ?? 0, 'total' => array_sum($amounts)];
    }

    /**
     * Whether a change with this mark is in the journal already. Inside
     * locked() the answer stays true until the end.
     */
    public function marked(int $userId, string $kind, string $mark): bool
    {
        global $wpdb;

        return $wpdb->get_var($wpdb->prepare(
            'SELECT id FROM %i WHERE user_id = %d AND kind = %s AND mark = %s LIMIT 1',
            self::journalTable(),
            $userId,
            $kind,
            $mark,
        )) !== null;
    }

    /**
     * What the journal adds up to. The balance must be the same.
     */
    public function historySum(int $userId): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare('SELECT SUM(amount) FROM %i WHERE user_id = %d', self::journalTable(), $userId));
    }

    /**
     * Sets the balance to what the journal adds up to, only when the shop
     * asks for it.
     */
    public function restore(int $userId): void
    {
        $this->locked($userId, function () use ($userId): void {
            Transaction::write('UPDATE %i SET balance = %d WHERE user_id = %d', self::accountsTable(), $this->historySum($userId), $userId);
            $this->refresh($userId);
        });
    }

    /**
     * The account an order already works with. It stays the same when the
     * order is later given to another customer.
     */
    public function orderUser(int $orderId): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare('SELECT user_id FROM %i WHERE order_id = %d ORDER BY id LIMIT 1', self::journalTable(), $orderId));
    }

    /**
     * Changes of an account, newest first.
     *
     * @return list<array{id: int, user_id: int, kind: string, amount: int, order_id: int, product_id: int, time: int, note: string, author: int, expires: int|null, source: int}>
     */
    public function rows(int $userId, int $limit, int $offset = 0): array
    {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM %i WHERE user_id = %d ORDER BY id DESC LIMIT %d OFFSET %d',
            self::journalTable(),
            $userId,
            $limit,
            $offset,
        ), ARRAY_A);

        return array_map(self::entry(...), is_array($rows) ? array_values($rows) : []);
    }

    /**
     * @return array{id: int, user_id: int, kind: string, amount: int, order_id: int, product_id: int, time: int, note: string, author: int, expires: int|null, source: int}|null
     */
    public function row(int $id): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %d', self::journalTable(), $id), ARRAY_A);

        return is_array($row) ? self::entry($row) : null;
    }

    /**
     * Whether the row is the first credit for its order or review. Every
     * change by hand, from a file or from code is a new one.
     *
     * @param array{id: int, user_id: int, kind: string, amount: int, order_id: int, product_id: int, time: int, note: string, author: int, expires: int|null, source: int} $row
     */
    public function isFirst(array $row): bool
    {
        global $wpdb;

        return in_array($row['kind'], [self::MANUAL, self::IMPORT, self::CODE], true) || $wpdb->get_var($wpdb->prepare(
            'SELECT id FROM %i WHERE user_id = %d AND kind = %s AND order_id = %d AND product_id = %d AND id < %d LIMIT 1',
            self::journalTable(),
            $row['user_id'],
            $row['kind'],
            $row['order_id'],
            $row['product_id'],
            $row['id'],
        )) === null;
    }

    /**
     * @param array<string, string|null> $row
     *
     * @return array{id: int, user_id: int, kind: string, amount: int, order_id: int, product_id: int, time: int, note: string, author: int, expires: int|null, source: int}
     */
    private static function entry(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'user_id' => (int) $row['user_id'],
            'kind' => (string) $row['kind'],
            'amount' => (int) $row['amount'],
            'order_id' => (int) $row['order_id'],
            'product_id' => (int) $row['product_id'],
            'time' => (int) strtotime($row['created_at'] . ' UTC'),
            'note' => (string) $row['note'],
            'author' => (int) $row['author_id'],
            'expires' => $row['expires_at'] === null ? null : (int) strtotime($row['expires_at'] . ' UTC'),
            'source' => (int) $row['source_id'],
        ];
    }

    /**
     * Grows with every change, so a form can tell that the account is not the
     * one it was opened with.
     */
    public function lastRow(int $userId): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare('SELECT MAX(id) FROM %i WHERE user_id = %d', self::journalTable(), $userId));
    }

    /**
     * The sum of the newest rows. The balance without it is the balance
     * before them.
     */
    public function sumOfNewest(int $userId, int $rows): int
    {
        global $wpdb;

        return $rows === 0 ? 0 : (int) $wpdb->get_var($wpdb->prepare(
            'SELECT SUM(amount) FROM (SELECT amount FROM %i WHERE user_id = %d ORDER BY id DESC LIMIT %d) newest',
            self::journalTable(),
            $userId,
            $rows,
        ));
    }

    /**
     * Removes the account with its history for good.
     */
    public function forget(int $userId): void
    {
        $this->locked($userId, static function () use ($userId): void {
            Transaction::write('DELETE FROM %i WHERE user_id = %d', self::journalTable(), $userId);
            Transaction::write('DELETE FROM %i WHERE user_id = %d', self::accountsTable(), $userId);
        });
    }

    public function countRows(int $userId): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE user_id = %d', self::journalTable(), $userId));
    }
}
