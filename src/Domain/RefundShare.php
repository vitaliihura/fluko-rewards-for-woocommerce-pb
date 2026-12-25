<?php

declare(strict_types=1);

namespace Fluko\Rewards\Domain;

defined('ABSPATH') || exit;

/**
 * Which part of an order line has been refunded, from 0 to 1.
 */
final class RefundShare
{
    /**
     * @param float $paid             Paid for the line.
     * @param float $refunded         Refunded for the line.
     * @param float $quantity         Pieces bought.
     * @param float $refundedQuantity Pieces refunded.
     */
    public static function line(float $paid, float $refunded, float $quantity, float $refundedQuantity): float
    {
        // A line paid with bonuses alone has no money to refund, so the
        // pieces decide.
        if ($paid <= 0.0) {
            return $quantity > 0.0 ? self::clamp($refundedQuantity / $quantity) : 0.0;
        }

        return self::clamp($refunded / $paid);
    }

    /**
     * Adds a refund that names no lines, such as a sum typed by hand or sent
     * by the payment provider. It takes the same part of everything left.
     *
     * @param float $line     Share the line already has.
     * @param float $loose    Money refunded without naming lines.
     * @param float $leftover Order total without the refunds that name lines.
     */
    public static function withLoose(float $line, float $loose, float $leftover): float
    {
        if ($loose <= 0.0) {
            return $line;
        }

        $share = $leftover > 0.0 ? self::clamp($loose / $leftover) : 1.0;

        return self::clamp(1.0 - (1.0 - $line) * (1.0 - $share));
    }

    /**
     * What is left of an amount after the refunded part.
     */
    public static function keep(int $units, float $share, int $decimals): int
    {
        return Amount::round($units * (1.0 - $share), $decimals);
    }

    private static function clamp(float $share): float
    {
        return max(0.0, min(1.0, $share));
    }
}
