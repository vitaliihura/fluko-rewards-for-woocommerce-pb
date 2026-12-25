<?php

declare(strict_types=1);

namespace Fluko\Rewards\Infrastructure\Ledger;

use Fluko\Rewards\Infrastructure\Cards\Cards;
use Fluko\Rewards\Kernel\DailyCron;
use Fluko\Rewards\Kernel\Hooks;
use Fluko\Rewards\Kernel\Log\Logger;
use Fluko\Rewards\Kernel\Module;

defined('ABSPATH') || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own tables, compared once a day.

/**
 * Once a day compares every balance with its journal. The plugin writes both
 * together, so a difference means that something else has touched the
 * tables: a backup restored in part, a query typed by hand. Nothing is
 * corrected by itself, the shop decides on the screen of the account.
 */
final class Audit implements Module
{
    public const OPTION = 'fluko_rewards_audit';

    private const MOST = 100;

    public function __construct(
        private readonly Hooks $hooks,
        private readonly Ledger $ledger,
        private readonly Cards $cards,
        private readonly Logger $logger,
    ) {}

    public function register(): void
    {
        $this->hooks->action(DailyCron::HOOK, $this->run(...), 10, 0);
    }

    public function run(): void
    {
        $accounts = self::differ(Ledger::accountsTable(), 'user_id', Ledger::journalTable(), 'user_id');
        $cards = self::differ(Cards::table(), 'id', Cards::journalTable(), 'card_id');
        update_option(self::OPTION, ['accounts' => $accounts, 'cards' => $cards], false);

        // An error is shown on the diagnostics screen and in Site Health for
        // a day, so it stays there until the shop has dealt with it.
        if ($accounts !== [] || $cards !== []) {
            $this->logger->error(
                'Some balances do not match their history. The Accounts and Gift cards tabs show which ones.',
                ['customers' => $accounts, 'cards' => $cards],
            );
        }
    }

    /**
     * Customers from the last check whose balance still differs.
     *
     * @return list<int>
     */
    public function accounts(): array
    {
        return $this->found('accounts', fn(int $id): bool => $this->ledger->balance($id) !== $this->ledger->historySum($id));
    }

    /**
     * @return list<int>
     */
    public function cards(): array
    {
        return $this->found('cards', fn(int $id): bool => ($this->cards->get($id)['balance'] ?? null) !== $this->cards->historySum($id));
    }

    /**
     * @param \Closure(int): bool $differs
     *
     * @return list<int>
     */
    private function found(string $what, \Closure $differs): array
    {
        $stored = get_option(self::OPTION, []);
        $ids = is_array($stored) && is_array($stored[$what] ?? null) ? array_map('intval', $stored[$what]) : [];

        return array_values(array_filter($ids, $differs));
    }

    /**
     * @return list<int>
     */
    private static function differ(string $table, string $key, string $journal, string $owner): array
    {
        global $wpdb;

        return array_values(array_map('intval', $wpdb->get_col($wpdb->prepare(
            'SELECT s.owner FROM (SELECT %i AS owner, SUM(amount) AS total FROM %i GROUP BY %i) s LEFT JOIN %i b ON b.%i = s.owner WHERE s.total <> COALESCE(b.balance, 0)
            UNION SELECT b.%i FROM %i b WHERE b.balance <> 0 AND NOT EXISTS (SELECT 1 FROM %i j WHERE j.%i = b.%i)
            LIMIT %d',
            $owner,
            $journal,
            $owner,
            $table,
            $key,
            $key,
            $table,
            $journal,
            $owner,
            $key,
            self::MOST,
        ))));
    }
}
