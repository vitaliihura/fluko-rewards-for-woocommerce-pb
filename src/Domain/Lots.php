<?php

declare(strict_types=1);

namespace Fluko\Rewards\Domain;

defined('ABSPATH') || exit;

/**
 * Splits a balance into the credits it consists of by reading the journal
 * from the start. Nothing else is stored, so the parts always add up to the
 * balance.
 *
 * - What expires first is spent first.
 * - Bonuses given back from an order return to the credits they came from,
 *   with the same date. If the date is over or too close, they get some time.
 * - A returned product takes back its own bonuses first.
 * - Below zero there is a debt, the next credits cover it.
 */
final class Lots
{
    public const EXPIRE = 'expire';
    public const SPEND = 'spend';
    public const MANUAL = 'manual';
    public const IMPORT = 'import';
    public const CODE = 'code';

    /** @var list<Lot> */
    private array $lots = [];

    /** @var array<int, list<array{0: Lot, 1: int}>> What an order has taken and from where. */
    private array $spent = [];

    private int $debt = 0;

    /**
     * @param \Closure(int): int $grace The earliest end for bonuses given back at this time.
     */
    private function __construct(private readonly \Closure $grace) {}

    /**
     * @param iterable<array{id: int, kind: string, amount: int, order_id: int, product_id: int, note: string, time: int, expires: int|null, source: int}> $rows  Oldest first.
     * @param \Closure(int): int $grace
     *
     * @return list<Lot> Credits with something left, those that expire first come first.
     */
    public static function of(iterable $rows, \Closure $grace): array
    {
        $self = new self($grace);

        foreach ($rows as $row) {
            $row['amount'] > 0 ? $self->add($row) : $self->remove($row);
        }

        return $self->open();
    }

    /**
     * @param array{id: int, kind: string, amount: int, order_id: int, product_id: int, note: string, time: int, expires: int|null, source: int} $row
     */
    private function add(array $row): void
    {
        $amount = $row['amount'];

        if ($row['kind'] === self::EXPIRE) {
            // The product came back after its bonuses had expired. The next
            // row takes them from this very credit.
            foreach ($this->lots as $lot) {
                if ($lot->id === $row['source']) {
                    $lot->left += $amount;

                    return;
                }
            }
        }

        if ($row['kind'] === self::SPEND) {
            $amount = $this->giveBack($row['order_id'], $amount, ($this->grace)($row['time']));
        }

        if ($amount > 0) {
            $this->credit(new Lot($row['id'], $row['kind'], $row['order_id'], $row['product_id'], $row['note'], $row['expires']), $amount);
        }
    }

    /**
     * What was taken last expires last and comes back first.
     *
     * @return int What the order has never taken.
     */
    private function giveBack(int $order, int $amount, int $earliest): int
    {
        while ($amount > 0 && ($this->spent[$order] ?? []) !== []) {
            [$lot, $taken] = array_pop($this->spent[$order]);
            $part = min($taken, $amount);
            $amount -= $part;

            if ($taken > $part) {
                $this->spent[$order][] = [$lot, $taken - $part];
            }

            $this->credit($lot->expires !== null && $lot->expires < $earliest ? $lot->until($earliest) : $lot, $part);
        }

        return $amount;
    }

    private function credit(Lot $lot, int $amount): void
    {
        $covered = min($this->debt, $amount);
        $this->debt -= $covered;
        $lot->left += $amount - $covered;

        if (! in_array($lot, $this->lots, true)) {
            $this->lots[] = $lot;
        }
    }

    /**
     * @param array{id: int, kind: string, amount: int, order_id: int, product_id: int, note: string, time: int, expires: int|null, source: int} $row
     */
    private function remove(array $row): void
    {
        $open = $this->open();
        $own = match ($row['kind']) {
            self::SPEND, self::MANUAL, self::IMPORT, self::CODE => [],
            self::EXPIRE => array_filter($open, static fn(Lot $lot): bool => $lot->id === $row['source']),
            default => array_filter($open, static fn(Lot $lot): bool => $lot->kind === $row['kind'] && $lot->order === $row['order_id'] && $lot->product === $row['product_id']),
        };
        $amount = -$row['amount'];

        foreach ([...$own, ...$open] as $lot) {
            $part = min($lot->left, $amount);

            if ($part === 0) {
                continue;
            }

            $lot->left -= $part;
            $amount -= $part;

            if ($row['kind'] === self::SPEND) {
                $this->spent[$row['order_id']][] = [$lot, $part];
            }
        }

        $this->debt += $amount;
    }

    /**
     * @return list<Lot>
     */
    private function open(): array
    {
        $open = array_values(array_filter($this->lots, static fn(Lot $lot): bool => $lot->left > 0));
        usort($open, static fn(Lot $a, Lot $b): int => [$a->expires ?? PHP_INT_MAX, $a->id] <=> [$b->expires ?? PHP_INT_MAX, $b->id]);

        return $open;
    }
}
