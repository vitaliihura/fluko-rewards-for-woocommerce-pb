<?php

declare(strict_types=1);

namespace Fluko\Rewards\Admin;

use Fluko\Rewards\Domain\Amount;
use Fluko\Rewards\Extension\PublicHooks;

defined('ABSPATH') || exit;

/**
 * Single source of truth for stored options: defaults live here, and every
 * value passes through sanitize before it reaches the database.
 */
final class Settings
{
    public const OPTION = 'fluko_rewards_options';
    public const NAME_LENGTH = 30;
    public const MAX_AMOUNT = 1000000;

    /**
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            'enabled' => false,
            // How the shop calls its bonuses, empty for the translated "Bonuses".
            'name' => '',
            // Percent of the price paid, for products without a rule of their own.
            'percent' => 1.0,
            // The part of the products an order may pay with bonuses, percent.
            'limit' => 30.0,
            // Days between a completed order and its bonuses.
            'delay' => 0,
            // Bonuses for a new account and for a review, zero for none.
            'register' => 0.0,
            'review' => 0.0,
            // Days a credit can be used, zero for no end, and how many days
            // before the end the customer gets a reminder.
            'expiry' => 0,
            'remind' => 14,
            // When the term started to count, not a field of the form.
            'resumed' => 0,
            // Gift cards are sold and accepted.
            'cards' => false,
            'delete_data' => false,
        ];
    }

    /**
     * @param mixed $input Raw submitted value.
     *
     * @return array<string, mixed>
     */
    public static function sanitize($input): array
    {
        $input = is_array($input) ? $input : [];
        $clean = self::defaults();

        $clean['enabled'] = ! empty($input['enabled']);
        $clean['name'] = is_string($input['name'] ?? null) ? mb_substr(sanitize_text_field($input['name']), 0, self::NAME_LENGTH) : '';
        $clean['percent'] = self::number($input['percent'] ?? null, $clean['percent'], 100.0);
        $clean['limit'] = self::number($input['limit'] ?? null, $clean['limit'], 100.0);
        $clean['delay'] = (int) self::number($input['delay'] ?? null, (float) $clean['delay'], 365.0);
        $clean['register'] = self::number($input['register'] ?? null, $clean['register'], (float) self::MAX_AMOUNT);
        $clean['review'] = self::number($input['review'] ?? null, $clean['review'], (float) self::MAX_AMOUNT);
        $clean['expiry'] = (int) self::number($input['expiry'] ?? null, (float) $clean['expiry'], 3650.0);
        $clean['remind'] = (int) self::number($input['remind'] ?? null, (float) $clean['remind'], 365.0);

        if (self::expires($clean)) {
            $before = self::all();
            $clean['resumed'] = self::expires($before) && (int) $before['resumed'] > 0 ? (int) $before['resumed'] : time();
        }

        $clean['cards'] = ! empty($input['cards']);
        $clean['delete_data'] = ! empty($input['delete_data']);

        return $clean;
    }

    /**
     * The word customers see. Phrases use it only as a label, so any word in
     * any language fits.
     */
    public static function name(): string
    {
        $name = self::all()['name'];

        return is_string($name) && $name !== '' ? $name : __('Bonuses', 'fluko-rewards-for-woocommerce');
    }

    /**
     * Whether bonuses expire. Not while customers cannot use them.
     *
     * @param array<string, mixed>|null $settings
     */
    public static function expires(?array $settings = null): bool
    {
        $settings ??= self::all();

        return $settings['enabled'] && $settings['expiry'] > 0;
    }

    /**
     * Whether the customer gets and spends bonuses now. What is on the
     * account stays there either way.
     *
     * @param int $userId Zero for a guest.
     */
    public static function open(int $userId): bool
    {
        return self::all()['enabled'] && PublicHooks::bool(PublicHooks::CUSTOMER_ALLOWED, true, $userId);
    }

    /**
     * Bonuses for an event, in units. Zero while the customer gets none.
     *
     * @param 'register'|'review' $event
     * @param int                 $userId Zero for a guest.
     */
    public static function amount(string $event, int $userId): int
    {
        $amount = Amount::floor(Amount::fromDecimal((float) self::all()[$event]), wc_get_price_decimals());

        return $amount > 0 && self::open($userId) ? $amount : 0;
    }

    private static function number(mixed $value, float $default, float $max): float
    {
        $value = is_string($value) ? str_replace(',', '.', trim($value)) : $value;

        return is_numeric($value) ? max(0.0, min($max, (float) $value)) : $default;
    }

    /**
     * @return array<string, mixed>
     */
    public static function all(): array
    {
        $stored = get_option(self::OPTION, []);

        return array_merge(self::defaults(), is_array($stored) ? $stored : []);
    }
}
