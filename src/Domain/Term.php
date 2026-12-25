<?php

declare(strict_types=1);

namespace Fluko\Rewards\Domain;

defined('ABSPATH') || exit;

/**
 * Terms end at midnight of the shop, so a date shown to a customer is a full
 * day they can still use.
 */
final class Term
{
    /** Bonuses that come back late can be used for at least this many days. */
    public const GRACE_DAYS = 14;

    /**
     * The first moment after the given number of days.
     */
    public static function end(int $time, int $days, \DateTimeZone $zone): int
    {
        return (new \DateTimeImmutable('@' . $time))->setTimezone($zone)->setTime(0, 0)->modify('+' . ($days + 1) . ' days')->getTimestamp();
    }

    /**
     * Days before the end when the customer is told. Never more than half of
     * the term: a reminder right after the credit helps nobody.
     */
    public static function reminder(int $wanted, int $term): int
    {
        return min($wanted, intdiv($term, 2));
    }
}
