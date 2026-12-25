<?php

declare(strict_types=1);

namespace Fluko\Rewards\Infrastructure\Mail;

use Fluko\Rewards\Domain\Amount;
use Fluko\Rewards\Infrastructure\Cart\SpendOffer;
use Fluko\Rewards\Infrastructure\Orders\Statement;

defined('ABSPATH') || exit;

/**
 * Reminds the customer to use the bonuses in time.
 */
final class ExpiringEmail extends AccountEmail
{
    public function __construct(string $templates)
    {
        $this->id = 'fluko_rewards_expiring';
        $this->title = __('Bonuses expire soon', 'fluko-rewards-for-woocommerce');
        $this->description = __('Sent to the customer before bonuses expire, if they have a term in the settings of Fluko Rewards.', 'fluko-rewards-for-woocommerce');

        parent::__construct($templates);
    }

    /**
     * @param non-empty-list<array{time: int, amount: int}> $upcoming
     */
    public function trigger(\WP_User $user, array $upcoming, int $balance): bool
    {
        return $this->sendTo($user, fn() => $this->about($upcoming, $balance));
    }

    protected function example(): void
    {
        $this->about([['time' => time() + WEEK_IN_SECONDS, 'amount' => 5 * Amount::SCALE]], 12 * Amount::SCALE);
    }

    /**
     * @param non-empty-list<array{time: int, amount: int}> $upcoming
     */
    private function about(array $upcoming, int $balance): void
    {
        $this->fill(
            [__('A part of your balance has to be used in time:', 'fluko-rewards-for-woocommerce'), self::balance($balance)],
            array_map(static fn(array $part): array => [
                'amount' => SpendOffer::format($part['amount']),
                'date' => Statement::lastDay($part['time']),
            ], $upcoming),
            ['{amount}' => SpendOffer::format($upcoming[0]['amount']), '{date}' => Statement::lastDay($upcoming[0]['time'])],
        );
    }

    public function get_default_subject(): string
    {
        return __('{bonuses} at {site_title}: use {amount} until {date}', 'fluko-rewards-for-woocommerce');
    }

    public function get_default_heading(): string
    {
        return __('{bonuses}: use {amount} until {date}', 'fluko-rewards-for-woocommerce');
    }
}
