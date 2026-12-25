<?php

declare(strict_types=1);

namespace Fluko\Rewards\Domain;

defined('ABSPATH') || exit;

/**
 * Splits a whole number between parts by their weight. The parts always add
 * up to the total, and no part gets more than its weight.
 */
final class Portions
{
    /**
     * @template K of array-key
     *
     * @param array<K, int> $weights
     *
     * @return array<K, int>
     */
    public static function byWeight(int $total, array $weights): array
    {
        $weights = array_map(static fn(int $weight): int => max(0, $weight), $weights);
        $sum = array_sum($weights);
        $total = max(0, min($total, $sum));

        if ($total === 0) {
            return array_map(static fn(): int => 0, $weights);
        }

        $parts = [];
        $rests = [];

        foreach ($weights as $key => $weight) {
            $exact = $total * $weight / $sum;
            $parts[$key] = min($weight, (int) floor($exact));
            $rests[$key] = $exact - $parts[$key];
        }

        // What rounding down left over goes to the largest remainders.
        $left = $total - array_sum($parts);
        arsort($rests);

        while ($left > 0) {
            foreach (array_keys($rests) as $key) {
                if ($left > 0 && $parts[$key] < $weights[$key]) {
                    ++$parts[$key];
                    --$left;
                }
            }
        }

        return $parts;
    }
}
