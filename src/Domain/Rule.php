<?php

declare(strict_types=1);

namespace Fluko\Rewards\Domain;

defined('ABSPATH') || exit;

/**
 * How many bonuses a product brings: a percent of what was paid for it, a
 * fixed sum for each piece, or nothing. Stored as "percent:1.5", "fixed:2"
 * or "none"; an empty value means that a wider rule decides.
 */
final class Rule
{
    public const PERCENT = 'percent';
    public const FIXED = 'fixed';
    public const NONE = 'none';

    private function __construct(
        private readonly string $type,
        private readonly float $value,
    ) {}

    public static function percent(float $value): self
    {
        return new self(self::PERCENT, max(0.0, min(100.0, $value)));
    }

    public static function fixed(float $value): self
    {
        return new self(self::FIXED, max(0.0, $value));
    }

    public static function none(): self
    {
        return self::fixed(0.0);
    }

    /**
     * Reads what the shop typed, null when it is not a number.
     */
    public static function build(string $type, string $value): ?self
    {
        if ($type === self::NONE) {
            return self::none();
        }

        $units = Amount::fromInput($value);

        return match (true) {
            $units === null => null,
            $type === self::PERCENT => self::percent($units / Amount::SCALE),
            $type === self::FIXED => self::fixed($units / Amount::SCALE),
            default => null,
        };
    }

    public static function parse(mixed $stored): ?self
    {
        if ($stored === self::NONE) {
            return self::none();
        }

        if (! is_string($stored) || preg_match('/^(percent|fixed):(\d+(?:\.\d+)?)$/', $stored, $match) !== 1) {
            return null;
        }

        return $match[1] === self::PERCENT ? self::percent((float) $match[2]) : self::fixed((float) $match[2]);
    }

    public function type(): string
    {
        return $this->type === self::FIXED && $this->value === 0.0 ? self::NONE : $this->type;
    }

    /**
     * The number for a form, empty when the rule has none.
     */
    public function value(): string
    {
        return $this->type() === self::NONE ? '' : rtrim(rtrim(number_format($this->value, 4, '.', ''), '0'), '.');
    }

    public function stored(): string
    {
        return $this->type() === self::NONE ? self::NONE : $this->type . ':' . $this->value();
    }

    /**
     * @param int $paid Units paid for all pieces together.
     */
    public function bonus(int $paid, float $quantity, int $decimals): int
    {
        if ($paid <= 0 || $quantity <= 0) {
            return 0;
        }

        $bonus = $this->type === self::PERCENT
            ? $paid * $this->value / 100
            : Amount::fromDecimal($this->value) * $quantity;

        // Never more than was paid: a free or almost free piece is no income.
        return min($paid, Amount::round($bonus, $decimals));
    }
}
