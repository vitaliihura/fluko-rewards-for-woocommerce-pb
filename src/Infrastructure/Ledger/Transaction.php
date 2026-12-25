<?php

declare(strict_types=1);

namespace Fluko\Rewards\Infrastructure\Ledger;

defined('ABSPATH') || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a balance must be written past every cache.

/**
 * Writes that are kept or dropped as a whole. Do not nest.
 */
final class Transaction
{
    private const ATTEMPTS = 5;

    /**
     * @template T
     *
     * @param callable(): T $work Runs again when the database has chosen it as the victim of a deadlock.
     *
     * @return T
     */
    public static function run(callable $work): mixed
    {
        for ($attempt = 1; ; ++$attempt) {
            wc_transaction_query('start', true);

            try {
                $result = $work();
                wc_transaction_query('commit', true);

                return $result;
            } catch (LedgerBusy $busy) {
                wc_transaction_query('rollback', true);

                if ($attempt >= self::ATTEMPTS) {
                    throw $busy;
                }

                usleep(random_int(5, 40) * 1000);
            } catch (\Throwable $error) {
                wc_transaction_query('rollback', true);

                throw $error;
            }
        }
    }

    /**
     * @return int Changed rows.
     */
    public static function write(string $query, mixed ...$args): int
    {
        global $wpdb;

        $hidden = $wpdb->suppress_errors(true);
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- every caller passes a constant query.
        $done = $wpdb->query($wpdb->prepare($query, ...$args));
        $wpdb->suppress_errors($hidden);

        if ($done !== false) {
            return (int) $done;
        }

        $error = (string) $wpdb->last_error;

        // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- goes to the log, never to a page.
        throw stripos($error, 'try restarting transaction') !== false
            ? new LedgerBusy($error)
            : new \RuntimeException('Could not write bonuses: ' . $error);
        // phpcs:enable
    }
}
