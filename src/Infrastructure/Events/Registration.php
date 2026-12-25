<?php

declare(strict_types=1);

namespace Fluko\Rewards\Infrastructure\Events;

use Fluko\Rewards\Admin\Settings;
use Fluko\Rewards\Infrastructure\Ledger\Ledger;
use Fluko\Rewards\Infrastructure\Ledger\LedgerBusy;
use Fluko\Rewards\Kernel\Hooks;
use Fluko\Rewards\Kernel\Module;

defined('ABSPATH') || exit;

/**
 * Bonuses for a new account: from "My account", the checkout, the page after
 * the order or the sign-up form of WordPress.
 */
final class Registration implements Module
{
    public const RETRY_ACTION = 'fluko_rewards_registration_due';

    public function __construct(
        private readonly Hooks $hooks,
        private readonly Ledger $ledger,
    ) {}

    public function register(): void
    {
        $this->hooks->action('user_register', $this->welcome(...));
        $this->hooks->action(self::RETRY_ACTION, $this->give(...));
    }

    /**
     * Accounts made by the staff, an import or a script are not a
     * registration: moving a shop must not hand out bonuses to everybody.
     */
    private function welcome(int $userId): void
    {
        $byOther = ! in_array(get_current_user_id(), [0, $userId], true);
        $byScript = (defined('WP_CLI') && WP_CLI) || (defined('WP_IMPORTING') && WP_IMPORTING) || wp_doing_cron();

        if (! $byOther && ! $byScript) {
            $this->give($userId);
        }
    }

    private function give(int $userId): void
    {
        $amount = Settings::amount('register', $userId);

        if ($amount === 0) {
            return;
        }

        try {
            $this->ledger->locked($userId, function () use ($userId, $amount): void {
                if ($this->ledger->event($userId, Ledger::REGISTER)['first'] === 0) {
                    $this->ledger->post($userId, Ledger::REGISTER, $amount);
                }
            });
        } catch (LedgerBusy) {
            as_schedule_single_action(time() + MINUTE_IN_SECONDS, self::RETRY_ACTION, [$userId], 'fluko-rewards');
        }
    }
}
