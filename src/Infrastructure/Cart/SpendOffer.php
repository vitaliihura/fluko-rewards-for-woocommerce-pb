<?php

declare(strict_types=1);

namespace Fluko\Rewards\Infrastructure\Cart;

use Fluko\Rewards\Admin\Settings;
use Fluko\Rewards\Domain\Amount;

defined('ABSPATH') || exit;

/**
 * What the customer sees and does about bonuses in the cart. The classic
 * pages and the blocks both use it.
 */
final class SpendOffer
{
    private const MESSAGE = 'fluko_rewards_message';

    public function __construct(private readonly CartBonuses $cart) {}

    /**
     * Null when there is nothing to offer: a guest, an empty account or a
     * cart that bonuses cannot pay for.
     *
     * @return array{balance: string, allowed: string, max: string, used: string}|null
     */
    public function data(): ?array
    {
        if (get_current_user_id() === 0 || WC()->cart === null || ! Settings::open(get_current_user_id())) {
            return null;
        }

        $balance = $this->cart->balance();
        $allowed = $balance > 0 ? $this->cart->allowed() : 0;

        if ($allowed === 0) {
            return null;
        }

        $used = $this->cart->used();

        return [
            'balance' => self::format($balance),
            'allowed' => self::format($allowed),
            // For the input field: no thousand separators.
            'max' => number_format($allowed / Amount::SCALE, wc_get_price_decimals(), wc_get_price_decimal_separator(), ''),
            'used' => $used > 0 ? self::format($used) : '',
        ];
    }

    /**
     * Applies what the customer typed and keeps the answer for the next
     * time the field is shown. Zero takes the bonuses out of the cart.
     */
    public function apply(string $input): void
    {
        $units = Amount::fromInput($input);

        if ($units === null) {
            $this->say(__('Enter how much to use, for example 5.', 'fluko-rewards-for-woocommerce'));

            return;
        }

        $units = Amount::floor($units, wc_get_price_decimals());
        $this->cart->want($units);
        WC()->cart?->calculate_totals();
        $used = $this->cart->used();

        if ($units === 0) {
            $this->say(__('Nothing from your account is used on this order.', 'fluko-rewards-for-woocommerce'));
        } elseif ($used === 0) {
            $this->cart->want(0);
            $this->say(__('Nothing from your account can be used on this order.', 'fluko-rewards-for-woocommerce'));
        } elseif ($used === $units) {
            $this->say(__('Applied to this order.', 'fluko-rewards-for-woocommerce'));
        } elseif ($used === Amount::floor($this->cart->balance(), wc_get_price_decimals())) {
            /* translators: %s: number of bonuses. */
            $this->say(sprintf(__('Your account has only %s, all of it is applied.', 'fluko-rewards-for-woocommerce'), self::format($used)));
        } else {
            /* translators: %s: number of bonuses. */
            $this->say(sprintf(__('No more than %s can be used on this order, this sum is applied.', 'fluko-rewards-for-woocommerce'), self::format($used)));
        }
    }

    public function say(string $message): void
    {
        WC()->session?->set(self::MESSAGE, $message);
    }

    /**
     * The answer to the last action, shown once.
     */
    public function message(): string
    {
        $message = WC()->session?->get(self::MESSAGE);
        WC()->session?->set(self::MESSAGE, null);

        return is_string($message) ? $message : '';
    }

    public static function format(int $units): string
    {
        return number_format($units / Amount::SCALE, wc_get_price_decimals(), wc_get_price_decimal_separator(), wc_get_price_thousand_separator());
    }
}
