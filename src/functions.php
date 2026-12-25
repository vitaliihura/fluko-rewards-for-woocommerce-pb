<?php

/**
 * Functions for other plugins and themes, the public contract together with
 * the hooks. Described in docs/functions.md.
 */

declare(strict_types=1);

use Fluko\Rewards\Admin\AccountsTab;
use Fluko\Rewards\Domain\Amount;
use Fluko\Rewards\Infrastructure\Ledger\Changes;
use Fluko\Rewards\Infrastructure\Ledger\Ledger;
use Fluko\Rewards\Infrastructure\Ledger\LedgerBusy;
use Fluko\Rewards\Plugin;

defined('ABSPATH') || exit;

/**
 * The balance of a customer, below zero after a return of what was spent.
 */
function fluko_rewards_get_balance(int $user_id): float
{
    return Plugin::instance()->container()->get(Ledger::class)->balance($user_id) / Amount::SCALE;
}

/**
 * Gives bonuses to a customer, or takes them off when the amount is below
 * zero. The customer sees the reason in the history.
 *
 * @param string $key Optional name of the event. A second call with the same key for the same customer changes nothing.
 *
 * @return bool|WP_Error False when the event with this key is counted already.
 */
function fluko_rewards_change_balance(int $user_id, float $amount, string $reason, string $key = ''): bool|WP_Error
{
    $units = is_finite($amount) && abs($amount) <= 1.0E+12 ? Amount::floor(abs(Amount::fromDecimal($amount)), wc_get_price_decimals()) : 0;
    $reason = trim(mb_substr(sanitize_text_field($reason), 0, AccountsTab::NOTE_LENGTH));

    if (get_userdata($user_id) === false) {
        return new WP_Error('fluko_rewards_no_customer', 'There is no such customer.');
    }

    if ($units === 0) {
        return new WP_Error('fluko_rewards_amount', 'The amount is zero or too large.');
    }

    if ($reason === '') {
        return new WP_Error('fluko_rewards_reason', 'The customer needs a reason.');
    }

    try {
        $result = Plugin::instance()->container()->get(Changes::class)->apply(
            $user_id,
            $amount < 0 ? -$units : $units,
            Ledger::CODE,
            $reason,
            // Any key fits, also a long one or with letters the column does not know.
            mark: $key === '' ? '' : hash('sha256', $key),
        );
    } catch (LedgerBusy) {
        return new WP_Error('fluko_rewards_busy', 'The account is busy, try again.');
    }

    return $result === Changes::SHORT
        ? new WP_Error('fluko_rewards_not_enough', 'The account holds less than that.')
        : $result === Changes::DONE;
}
