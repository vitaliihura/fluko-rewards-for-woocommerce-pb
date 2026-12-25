<?php

declare(strict_types=1);

namespace Fluko\Rewards\Infrastructure\Mail;

use Fluko\Rewards\Domain\Amount;
use Fluko\Rewards\Infrastructure\Cart\SpendOffer;
use Fluko\Rewards\Infrastructure\Orders\Statement;

defined('ABSPATH') || exit;

/**
 * Tells the customer about new bonuses.
 */
final class CreditedEmail extends AccountEmail
{
    public function __construct(string $templates)
    {
        $this->id = 'fluko_rewards_credited';
        $this->title = __('Bonuses added', 'fluko-rewards-for-woocommerce');
        $this->description = __('Sent to the customer when an order or a review has brought bonuses, or when the store has added them by hand.', 'fluko-rewards-for-woocommerce');

        parent::__construct($templates);
    }

    /**
     * @param int|null $expires The first moment the sum cannot be used.
     */
    public function trigger(\WP_User $user, int $amount, string $reason, int $balance, ?int $expires): bool
    {
        return $this->sendTo($user, fn() => $this->about($amount, $reason, $balance, $expires));
    }

    protected function example(): void
    {
        $this->about(5 * Amount::SCALE, Statement::forOrder('123'), 12 * Amount::SCALE, null);
    }

    private function about(int $amount, string $reason, int $balance, ?int $expires): void
    {
        $sum = '+' . SpendOffer::format($amount);
        $lines = [$sum . ': ' . $reason];

        if ($expires !== null) {
            /* translators: %s: date. */
            $lines[] = sprintf(__('Use this sum until %s.', 'fluko-rewards-for-woocommerce'), Statement::lastDay($expires));
        }

        $lines[] = self::balance($balance);
        $this->fill($lines, [], ['{amount}' => $sum]);
    }

    public function get_default_subject(): string
    {
        return __('{bonuses} at {site_title}: {amount}', 'fluko-rewards-for-woocommerce');
    }

    public function get_default_heading(): string
    {
        return __('{bonuses}: {amount}', 'fluko-rewards-for-woocommerce');
    }
}
