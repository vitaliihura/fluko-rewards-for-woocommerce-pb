<?php

declare(strict_types=1);

namespace Fluko\Rewards\Infrastructure\Mail;

use Fluko\Rewards\Admin\Settings;
use Fluko\Rewards\Extension\PublicHooks;
use Fluko\Rewards\Infrastructure\Cards\Cards;
use Fluko\Rewards\Infrastructure\Ledger\Expiry;
use Fluko\Rewards\Infrastructure\Ledger\Ledger;
use Fluko\Rewards\Infrastructure\Orders\Statement;
use Fluko\Rewards\Kernel\Hooks;
use Fluko\Rewards\Kernel\Module;
use Fluko\Rewards\Kernel\PluginInfo;

defined('ABSPATH') || exit;

/**
 * Adds the emails to WooCommerce and sends them in the background: neither
 * the customer at checkout nor the shop on the order screen waits for them.
 */
final class Mailer implements Module
{
    public const CREDITED_ACTION = 'fluko_rewards_credited_mail';
    public const EXPIRING_ACTION = 'fluko_rewards_expiring_mail';
    public const CARD_ACTION = 'fluko_rewards_card_mail';

    /**
     * A new account gets an email from WooCommerce already, and a file of
     * the shop must not send thousands of emails at once.
     */
    private const TOLD = [Ledger::EARN, Ledger::REVIEW, Ledger::MANUAL, Ledger::CODE];

    private ?CreditedEmail $credited = null;
    private ?ExpiringEmail $expiring = null;
    private ?CardEmail $card = null;

    public function __construct(
        private readonly PluginInfo $info,
        private readonly Hooks $hooks,
        private readonly Ledger $ledger,
        private readonly Expiry $expiry,
        private readonly Cards $cards,
    ) {}

    public function register(): void
    {
        $this->hooks->filter('woocommerce_email_classes', function (array $emails): array {
            $emails['Fluko_Rewards_Credited_Email'] = $this->credited();
            $emails['Fluko_Rewards_Expiring_Email'] = $this->expiring();
            $emails['Fluko_Rewards_Card_Email'] = $this->card();

            return $emails;
        });
        $this->hooks->action(PublicHooks::BALANCE_CHANGED, $this->plan(...), 10, 5);
        $this->hooks->action(self::CREDITED_ACTION, $this->sendCredited(...));
        $this->hooks->action(self::EXPIRING_ACTION, $this->sendExpiring(...));
        $this->hooks->action(self::CARD_ACTION, $this->sendCard(...));
    }

    /**
     * @return bool False when the mail server refused it, or there is nothing to send.
     */
    public function sendCard(int $cardId): bool
    {
        $card = $this->cards->get($cardId);

        // The order was cancelled before the email went out.
        if ($card === null || $card['balance'] <= 0 || $card['blocked']) {
            return false;
        }

        WC()->mailer();

        return $this->card()->trigger($card);
    }

    private function plan(int $userId, float $amount, string $kind, int $orderId, int $entryId): void
    {
        if ($amount > 0 && in_array($kind, self::TOLD, true)) {
            as_enqueue_async_action(self::CREDITED_ACTION, [$entryId], 'fluko-rewards');
        }
    }

    private function sendCredited(int $entryId): void
    {
        $row = $this->ledger->row($entryId);
        $user = $row === null ? false : get_userdata($row['user_id']);

        // An order moved back and forth or a review published again is no news.
        if ($row === null || ! $user instanceof \WP_User || ! $this->ledger->isFirst($row)) {
            return;
        }

        WC()->mailer();
        $this->credited()->trigger($user, $row['amount'], Statement::reason($row), $this->ledger->balance($user->ID), $row['expires']);
    }

    private function sendExpiring(int $userId): void
    {
        $user = get_userdata($userId);
        $horizon = Expiry::horizon();
        $upcoming = array_values(array_filter($this->expiry->upcoming($userId), static fn(array $part): bool => $part['time'] <= $horizon));

        if (! $user instanceof \WP_User || $upcoming === [] || ! Settings::open($userId)) {
            return;
        }

        WC()->mailer();
        $this->expiring()->trigger($user, $upcoming, $this->ledger->balance($userId));
    }

    private function card(): CardEmail
    {
        return $this->card ??= new CardEmail($this->info->dir() . 'templates/');
    }

    private function credited(): CreditedEmail
    {
        return $this->credited ??= new CreditedEmail($this->info->dir() . 'templates/');
    }

    private function expiring(): ExpiringEmail
    {
        return $this->expiring ??= new ExpiringEmail($this->info->dir() . 'templates/');
    }
}
