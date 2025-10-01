<?php

namespace NarpatBishnoi\UserDiscounts\Support;

class Math
{
    public static function roundCents(float $value): int
    {
        // value is in cents (float), return int cents using configured mode
        $mode = config('discounts.rounding.mode', PHP_ROUND_HALF_UP);
        return (int) round($value, 0, $mode);
    }

    /**
     * Proportionally scale line amounts to a target total (integer cents).
     * Deterministic: largest-remainder method in existing order.
     *
     * @param array<int,int> $amounts  each line's cents
     * @return array{scaled: array<int,int>, total:int}
     */
    public static function scaleToTotal(array $amounts, int $targetTotal): array
    {
        $sum = array_sum($amounts);
        if ($sum <= 0 || $targetTotal >= $sum) {
            return ['scaled' => $amounts, 'total' => $sum];
        }

        $ratio = $targetTotal / $sum;
        $floors = [];
        $remainders = [];
        foreach ($amounts as $i => $amt) {
            $scaled = $amt * $ratio;
            $floors[$i] = (int) floor($scaled);
            $remainders[$i] = $scaled - $floors[$i];
        }

        $allocated = array_sum($floors);
        $leftover = $targetTotal - $allocated;

        // allocate remaining cents by largest remainder, tie-broken by original order
        arsort($remainders, SORT_NUMERIC);
        foreach (array_keys($remainders) as $i) {
            if ($leftover <= 0) break;
            $floors[$i] += 1;
            $leftover -= 1;
        }

        ksort($floors);
        return ['scaled' => array_values($floors), 'total' => $targetTotal];
    }
}
