<?php

declare(strict_types=1);

namespace Fluko\Rewards\Infrastructure\Ledger;

use Fluko\Rewards\Domain\Amount;
use Fluko\Rewards\Domain\BalanceFile;
use Fluko\Rewards\Kernel\DailyCron;
use Fluko\Rewards\Kernel\Hooks;
use Fluko\Rewards\Kernel\Module;

defined('ABSPATH') || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the check must see the accounts of this moment.

/**
 * Changes many balances from a file. First the file is only checked and the
 * shop sees what would happen, then it is applied in parts.
 *
 * Every line leaves a mark made of the amount and the reason. The same file
 * loaded again, or a part that ran twice, finds the marks and changes nothing.
 *
 * @phpstan-type State array{id: string, state: string, time: int, author: int, reason: string, total: int, rows: list<array{0: int, 1: int}>, problems: list<array{line: int, email: string, why: string}>, skipped: int, at: int, done: int, late: int}
 */
final class Import implements Module
{
    public const OPTION = 'fluko_rewards_import';
    public const NEXT_ACTION = 'fluko_rewards_import_next';
    public const MOST_ROWS = 10000;

    public const CHECKED = 'checked';
    public const RUNNING = 'running';
    public const FINISHED = 'finished';

    private const BATCH = 200;
    private const LOOKUP = 500;
    private const PROBLEMS = 50;

    public function __construct(
        private readonly Hooks $hooks,
        private readonly Ledger $ledger,
        private readonly Changes $changes,
    ) {}

    public function register(): void
    {
        $this->hooks->action(self::NEXT_ACTION, $this->work(...));
        $this->hooks->action(DailyCron::HOOK, $this->forgetOld(...), 10, 0);
    }

    /**
     * @return State|null
     */
    public function state(): ?array
    {
        $state = get_option(self::OPTION);

        /** @var State|null */
        return is_array($state) && isset($state['id']) ? $state : null;
    }

    /**
     * Reads the file and works out what it would change. Nothing changes yet.
     *
     * @return string Empty when the check is ready, otherwise why the file does not fit: running, format, empty or long.
     */
    public function check(string $content, string $reason, int $author): string
    {
        if (($this->state()['state'] ?? '') === self::RUNNING) {
            return 'running';
        }

        $lines = BalanceFile::read($content);

        if ($lines === null) {
            return 'format';
        }

        if ($lines === [] || count($lines) > self::MOST_ROWS) {
            return $lines === [] ? 'empty' : 'long';
        }

        $rows = [];
        $problems = [];
        $seen = [];

        foreach (array_chunk($lines, self::LOOKUP) as $chunk) {
            $ids = self::customers(array_column($chunk, 'email'));
            $balances = $this->balances(array_values($ids));
            $marks = $this->marks(array_values($ids));

            foreach ($chunk as $line) {
                $id = $ids[$line['email']] ?? 0;
                $units = $line['units'];
                $units = $units === null ? 0 : ($units < 0 ? -1 : 1) * Amount::floor(abs($units), wc_get_price_decimals());
                $why = match (true) {
                    $id === 0 => 'unknown',
                    $units === 0 => 'amount',
                    isset($seen[$id]) => 'twice',
                    isset($marks[$id . ':' . self::mark($units, $reason)]) => 'repeated',
                    $units < 0 && -$units > ($balances[$id] ?? 0) => 'short',
                    default => '',
                };
                $seen[$id] = true;

                if ($why === '') {
                    $rows[] = [$id, $units];
                } else {
                    $problems[] = ['line' => $line['line'], 'email' => mb_substr($line['email'], 0, 100), 'why' => $why];
                }
            }
        }

        $this->save([
            'id' => wp_generate_uuid4(),
            'state' => self::CHECKED,
            'time' => time(),
            'author' => $author,
            'reason' => $reason,
            'total' => count($rows),
            'rows' => $rows,
            'problems' => array_slice($problems, 0, self::PROBLEMS),
            'skipped' => count($problems),
            'at' => 0,
            'done' => 0,
            'late' => 0,
        ]);

        return '';
    }

    /**
     * @param string $id The check the shop has seen, another file may have been loaded since.
     */
    public function start(string $id): bool
    {
        $state = $this->state();

        if ($state === null || $state['id'] !== $id || $state['state'] !== self::CHECKED || $state['total'] === 0) {
            return false;
        }

        $state['state'] = self::RUNNING;
        $this->save($state);
        $this->work($id);

        return true;
    }

    /**
     * Applies the next part and leaves the rest to the background.
     */
    public function work(string $id): void
    {
        $state = $this->state();

        if ($state === null || $state['id'] !== $id || $state['state'] !== self::RUNNING) {
            return;
        }

        foreach (array_slice($state['rows'], $state['at'], self::BATCH) as [$userId, $units]) {
            ++$state['at'];

            try {
                $result = get_userdata($userId) === false
                    ? Changes::SHORT
                    : $this->changes->apply($userId, $units, Ledger::IMPORT, $state['reason'], $state['author'], self::mark($units, $state['reason']));
            } catch (LedgerBusy) {
                $result = Changes::SHORT;
            }

            // A repeated line was applied by a run that stopped half way.
            $result === Changes::SHORT ? ++$state['late'] : ++$state['done'];
        }

        if ($state['at'] < $state['total']) {
            $this->save($state);
            as_enqueue_async_action(self::NEXT_ACTION, [$id], 'fluko-rewards');

            return;
        }

        // The result stays, the addresses do not.
        $this->save(['state' => self::FINISHED, 'rows' => [], 'problems' => []] + $state);
    }

    public function forget(): void
    {
        if (($this->state()['state'] ?? '') !== self::RUNNING) {
            delete_option(self::OPTION);
        }
    }

    private function forgetOld(): void
    {
        if (($this->state()['time'] ?? time()) < time() - DAY_IN_SECONDS) {
            $this->forget();
        }
    }

    /**
     * @param State $state
     */
    private function save(array $state): void
    {
        update_option(self::OPTION, $state, false);
    }

    private static function mark(int $units, string $reason): string
    {
        return hash('sha256', $units . '|' . $reason);
    }

    /**
     * @param list<string> $emails
     *
     * @return array<string, int>
     */
    private static function customers(array $emails): array
    {
        global $wpdb;

        $marks = implode(',', array_fill(0, count($emails), '%s'));
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- $marks holds placeholders only, one for each address.
        $rows = $wpdb->get_results($wpdb->prepare("SELECT ID, user_email FROM %i WHERE user_email IN ({$marks})", $wpdb->users, ...$emails), ARRAY_A);
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
        $found = [];

        foreach (is_array($rows) ? $rows : [] as $row) {
            $found[strtolower((string) $row['user_email'])] = (int) $row['ID'];
        }

        return $found;
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, int>
     */
    private function balances(array $ids): array
    {
        global $wpdb;

        if ($ids === []) {
            return [];
        }

        $marks = implode(',', array_fill(0, count($ids), '%d'));
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- $marks holds placeholders only, one for each id.
        $rows = $wpdb->get_results($wpdb->prepare("SELECT user_id, balance FROM %i WHERE user_id IN ({$marks})", Ledger::accountsTable(), ...$ids), ARRAY_A);
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders

        return array_map('intval', array_column(is_array($rows) ? $rows : [], 'balance', 'user_id'));
    }

    /**
     * @param list<int> $ids
     *
     * @return array<string, int> By customer and mark.
     */
    private function marks(array $ids): array
    {
        global $wpdb;

        if ($ids === []) {
            return [];
        }

        $marks = implode(',', array_fill(0, count($ids), '%d'));
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- $marks holds placeholders only, one for each id.
        $rows = $wpdb->get_results($wpdb->prepare("SELECT user_id, mark FROM %i WHERE kind = %s AND user_id IN ({$marks})", Ledger::journalTable(), Ledger::IMPORT, ...$ids), ARRAY_A);
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders

        return array_flip(array_map(static fn(array $row): string => $row['user_id'] . ':' . $row['mark'], is_array($rows) ? array_values($rows) : []));
    }

    /**
     * Balance now of the customers in the check, for the preview.
     *
     * @param State $state
     *
     * @return list<array{user: int, now: int, change: int}>
     */
    public function preview(array $state, int $limit): array
    {
        return array_map(
            fn(array $row): array => ['user' => $row[0], 'now' => $this->ledger->balance($row[0]), 'change' => $row[1]],
            array_slice($state['rows'], 0, $limit),
        );
    }
}
