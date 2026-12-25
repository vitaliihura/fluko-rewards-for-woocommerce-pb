<?php

declare(strict_types=1);

namespace Fluko\Rewards\Infrastructure\Ledger;

use Fluko\Rewards\Admin\Settings;
use Fluko\Rewards\Domain\Term;
use Fluko\Rewards\Infrastructure\Mail\Mailer;
use Fluko\Rewards\Kernel\DailyCron;
use Fluko\Rewards\Kernel\Hooks;
use Fluko\Rewards\Kernel\Module;

defined('ABSPATH') || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own tables, read and written once a day.

/**
 * Takes off what was not used in time and reminds the customers before that.
 * Runs once a day, so a customer may have some hours more, never less.
 *
 * While the plugin or the term is turned off, nothing expires. After the
 * switch back customers always have some days to use what is overdue.
 */
final class Expiry implements Module
{
    public const NEXT_ACTION = 'fluko_rewards_expiry_next';

    private const BATCH = 100;

    public function __construct(
        private readonly Hooks $hooks,
        private readonly Ledger $ledger,
    ) {}

    public function register(): void
    {
        $this->hooks->action(DailyCron::HOOK, $this->run(...), 10, 0);
        $this->hooks->action(self::NEXT_ACTION, $this->run(...), 10, 0);
    }

    public function run(): void
    {
        if (! Settings::expires()) {
            return;
        }

        $full = $this->burn();
        $full = $this->remind() || $full;

        if ($full) {
            as_enqueue_async_action(self::NEXT_ACTION, [], 'fluko-rewards');
        }
    }

    /**
     * Takes off what one customer has not used until this moment.
     */
    public function expire(int $userId, int $now): void
    {
        $this->ledger->locked($userId, function () use ($userId, $now): void {
            foreach ($this->ledger->lots($userId) as $lot) {
                if ($lot->expires !== null && $lot->expires <= $now) {
                    $this->ledger->post($userId, Ledger::EXPIRE, -$lot->left, $lot->order, $lot->note, productId: $lot->product, sourceId: $lot->id);
                }
            }

            $this->ledger->refresh($userId);
        });
    }

    /**
     * What a customer has to use in time, by date.
     *
     * @return list<array{time: int, amount: int}> The first moment it is gone, soonest first.
     */
    public function upcoming(int $userId): array
    {
        if (! Settings::expires()) {
            return [];
        }

        $dates = [];

        foreach ($this->ledger->lots($userId) as $lot) {
            if ($lot->expires !== null) {
                $time = max($lot->expires, self::earliest());
                $dates[$time] = ($dates[$time] ?? 0) + $lot->left;
            }
        }

        ksort($dates);
        $upcoming = [];

        foreach ($dates as $time => $amount) {
            if ($time > time()) {
                $upcoming[] = ['time' => $time, 'amount' => $amount];
            }
        }

        return $upcoming;
    }

    /**
     * How far ahead a reminder looks. Twice the notice, so the next one is
     * not needed the day after: a customer gets one reminder per notice at most.
     */
    public static function horizon(): int
    {
        return time() + 2 * self::notice();
    }

    private static function notice(): int
    {
        $settings = Settings::all();

        return DAY_IN_SECONDS * Term::reminder((int) $settings['remind'], (int) $settings['expiry']);
    }

    /**
     * Nothing expires before this moment, whatever its date says.
     */
    private static function earliest(): int
    {
        return Term::end((int) Settings::all()['resumed'], Term::GRACE_DAYS, wp_timezone());
    }

    /**
     * @return bool Whether there may be more accounts.
     */
    private function burn(): bool
    {
        global $wpdb;

        $now = time();

        if (self::earliest() > $now) {
            return false;
        }

        $ids = array_map('intval', $wpdb->get_col($wpdb->prepare(
            'SELECT user_id FROM %i WHERE expires_at <= %s ORDER BY expires_at LIMIT %d',
            Ledger::accountsTable(),
            gmdate('Y-m-d H:i:s', $now),
            self::BATCH,
        )));

        foreach ($ids as $userId) {
            try {
                $this->expire($userId, $now);
            } catch (LedgerBusy) {
                // The customer is buying right now, tomorrow is fine too.
                continue;
            }
        }

        return count($ids) === self::BATCH;
    }

    /**
     * @return bool Whether there may be more accounts.
     */
    private function remind(): bool
    {
        global $wpdb;

        $now = time();
        $notice = self::notice();

        if ($notice === 0) {
            return false;
        }

        // Counted to the last day, which itself still has some hours left.
        $until = $now + $notice + DAY_IN_SECONDS;

        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT user_id, reminded_until FROM %i WHERE expires_at <= %s AND (reminded_until IS NULL OR reminded_until < %s) ORDER BY expires_at LIMIT %d',
            Ledger::accountsTable(),
            gmdate('Y-m-d H:i:s', $until),
            gmdate('Y-m-d H:i:s', $until),
            self::BATCH,
        ), ARRAY_A);
        $rows = is_array($rows) ? $rows : [];

        foreach ($rows as $row) {
            $userId = (int) $row['user_id'];
            $told = $row['reminded_until'] === null ? 0 : (int) strtotime($row['reminded_until'] . ' UTC');
            $new = array_filter($this->upcoming($userId), static fn(array $part): bool => $part['time'] > $told && $part['time'] <= $until);

            // Marked first: a reminder that got lost is better than two.
            $marked = $wpdb->query($wpdb->prepare(
                'UPDATE %i SET reminded_until = %s WHERE user_id = %d AND (reminded_until IS NULL OR reminded_until < %s)',
                Ledger::accountsTable(),
                gmdate('Y-m-d H:i:s', $new === [] ? $until : self::horizon()),
                $userId,
                gmdate('Y-m-d H:i:s', $until),
            ));

            if ($new !== [] && $marked === 1) {
                as_enqueue_async_action(Mailer::EXPIRING_ACTION, [$userId], 'fluko-rewards');
            }
        }

        return count($rows) === self::BATCH;
    }
}
