<?php

declare(strict_types=1);

namespace Fluko\Rewards\Infrastructure\Ledger;

defined('ABSPATH') || exit;

/**
 * One change of a balance that comes from outside of the shop events: a line
 * of a file or a call from other code.
 */
final class Changes
{
    public const DONE = 'done';
    public const REPEATED = 'repeated';
    public const SHORT = 'short';

    public function __construct(private readonly Ledger $ledger) {}

    /**
     * @param int    $amount Units, below zero to take off.
     * @param string $mark   A second change with the same mark does nothing. Empty for no such check.
     *
     * @return self::DONE|self::REPEATED|self::SHORT
     */
    public function apply(int $userId, int $amount, string $kind, string $reason, int $authorId = 0, string $mark = ''): string
    {
        return $this->ledger->locked($userId, function () use ($userId, $amount, $kind, $reason, $authorId, $mark): string {
            if ($mark !== '' && $this->ledger->marked($userId, $kind, $mark)) {
                return self::REPEATED;
            }

            if ($amount < 0 && -$amount > $this->ledger->balance($userId)) {
                return self::SHORT;
            }

            $this->ledger->post($userId, $kind, $amount, 0, $reason, $authorId, mark: $mark);

            return self::DONE;
        });
    }
}
