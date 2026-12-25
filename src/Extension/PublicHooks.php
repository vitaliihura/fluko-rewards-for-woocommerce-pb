<?php

declare(strict_types=1);

namespace Fluko\Rewards\Extension;

defined('ABSPATH') || exit;

/**
 * The public hooks of the plugin, the contract with other code. Every hook
 * the plugin fires is named here and described in docs/hooks.md; a test
 * keeps the two lists equal. Rules: docs/fluko/03-standards.md, section 6.2
 * in the workshop.
 *
 * Filters go through this class. A callback that throws or returns a value
 * of the wrong type does not break the plugin: it keeps its own value and
 * writes a warning to its log once per request and hook. An exception also
 * stops the callbacks after it on that hook, as in WordPress.
 */
final class PublicHooks
{
    /** Fires once the plugin has wired itself up. */
    public const LOADED = 'fluko_rewards_loaded';

    /** The balance of a customer has changed. */
    public const BALANCE_CHANGED = 'fluko_rewards_balance_changed';

    /** How many bonuses a product brings. */
    public const EARN_AMOUNT = 'fluko_rewards_earn_amount';

    /** Whether a customer takes part in the program. */
    public const CUSTOMER_ALLOWED = 'fluko_rewards_customer_allowed';

    /** The most an order may take from the account. */
    public const SPEND_LIMIT = 'fluko_rewards_spend_limit';

    /** A gift card has been sold and paid. */
    public const CARD_ISSUED = 'fluko_rewards_card_issued';

    /** Template file used for a storefront part. */
    public const TEMPLATE = 'fluko_rewards_template';

    /** Folder of the own log files when WooCommerce does not keep the log. */
    public const LOG_DIRECTORY = 'fluko_rewards_log_directory';

    /** Days the own log files are kept. */
    public const LOG_RETENTION_DAYS = 'fluko_rewards_log_retention_days';

    /** @var (\Closure(string, array<string, mixed>): void)|null */
    private static ?\Closure $report = null;

    /** @var array<string, true> Hooks already reported in this request. */
    private static array $reported = [];

    /**
     * Where problems with callbacks go, the plugin log.
     *
     * @param \Closure(string, array<string, mixed>): void $report
     */
    public static function reportTo(\Closure $report): void
    {
        self::$report = $report;
    }

    /**
     * @param (\Closure(string): bool)|null $valid Extra check of the result.
     */
    public static function string(string $hook, string $value, ?\Closure $valid = null, mixed ...$args): string
    {
        return self::filter(
            $hook,
            $value,
            static function (mixed $result) use ($valid): ?string {
                if (! is_string($result) && ! is_int($result) && ! is_float($result)) {
                    return null;
                }

                $result = (string) $result;

                return $valid === null || $valid($result) ? $result : null;
            },
            ...$args,
        );
    }

    public static function bool(string $hook, bool $value, mixed ...$args): bool
    {
        return self::filter($hook, $value, static fn(mixed $result): ?bool => is_bool($result) ? $result : null, ...$args);
    }

    public static function int(string $hook, int $value, mixed ...$args): int
    {
        return self::filter(
            $hook,
            $value,
            static fn(mixed $result): ?int => is_int($result) || (is_string($result) && ctype_digit($result)) ? (int) $result : null,
            ...$args,
        );
    }

    /**
     * @template T
     *
     * @param T                        $value
     * @param \Closure(mixed): (T|null) $accept Returns the accepted result or null.
     *
     * @return T
     */
    public static function filter(string $hook, mixed $value, \Closure $accept, mixed ...$args): mixed
    {
        if ($hook === '' || ! function_exists('apply_filters')) {
            return $value;
        }

        try {
            // Core hooks take positional arguments only, so named arguments
            // given to this method lose their keys here.
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- every name is a constant of this class.
            $result = apply_filters($hook, $value, ...array_values($args));
        } catch (\Throwable $error) {
            self::problem($hook, 'A callback on the hook %s failed; the plugin used its own value.', ['exception' => $error]);

            return $value;
        }

        if ($result === $value) {
            return $value;
        }

        $accepted = $accept($result);

        if ($accepted === null) {
            self::problem($hook, 'A callback on the hook %s returned a value the plugin cannot use; the plugin used its own value.', ['type' => get_debug_type($result)]);

            return $value;
        }

        return $accepted;
    }

    /**
     * For filters of a sum.
     */
    public static function notNegative(mixed $result): ?float
    {
        return is_numeric($result) && is_finite((float) $result) && $result >= 0 ? (float) $result : null;
    }

    public static function action(string $hook, mixed ...$args): void
    {
        if ($hook === '' || ! function_exists('do_action')) {
            return;
        }

        try {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- every name is a constant of this class.
            do_action($hook, ...array_values($args));
        } catch (\Throwable $error) {
            self::problem($hook, 'A callback on the hook %s failed; the plugin went on without it.', ['exception' => $error]);
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    private static function problem(string $hook, string $message, array $context): void
    {
        // Marked before the report: the log itself reads LOG_DIRECTORY, and a
        // broken callback there must not report itself again.
        if (isset(self::$reported[$hook]) || self::$report === null) {
            return;
        }

        self::$reported[$hook] = true;
        (self::$report)(sprintf($message, $hook), ['hook' => $hook] + $context);
    }
}
