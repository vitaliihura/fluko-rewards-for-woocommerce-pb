<?php

declare(strict_types=1);

namespace Fluko\Rewards\Domain;

defined('ABSPATH') || exit;

/**
 * Bonuses are counted in whole ten-thousandths of the shop currency. Whole
 * numbers add up without rounding drift, and four places hold every currency
 * WooCommerce knows.
 */
final class Amount
{
    public const SCALE = 10000;
    private const PLACES = 4;

    public static function fromDecimal(float|string $value): int
    {
        return (int) round((float) $value * self::SCALE);
    }

    /**
     * Reads what a customer typed: "5", "5.50", "1 000,50". Null when it is
     * not a sum.
     */
    public static function fromInput(string $input): ?int
    {
        $input = (string) preg_replace('/[\s\x{00A0}\x{202F}\']+/u', '', $input);
        // The last separator is the decimal one, the others split thousands.
        $input = (string) preg_replace('/[.,](?=.*[.,])/', '', $input);
        $input = str_replace(',', '.', $input);

        return preg_match('/^\d{1,12}(?:\.\d*)?$/', $input) === 1 ? self::fromDecimal($input) : null;
    }

    public static function toDecimal(int $units): string
    {
        return ($units < 0 ? '-' : '') . sprintf('%d.%04d', intdiv(abs($units), self::SCALE), abs($units) % self::SCALE);
    }

    /**
     * Units in one cent, or in whatever the smallest coin of the shop is.
     */
    public static function step(int $decimals): int
    {
        return 10 ** (self::PLACES - max(0, min(self::PLACES, $decimals)));
    }

    /**
     * Rounds to the coins of the shop, halves away from zero.
     */
    public static function round(float $units, int $decimals): int
    {
        $step = self::step($decimals);

        // The inner rounding removes float noise: 1.005 * 100 is 100.49999.
        return (int) (round(round($units / $step, 6)) * $step);
    }

    /**
     * Rounds down, for limits that must not be passed.
     */
    public static function floor(float $units, int $decimals): int
    {
        $step = self::step($decimals);

        return (int) (floor(round($units / $step, 6)) * $step);
    }
}
