<?php

namespace App\Support;

class Split
{
    /**
     * Shares out an amount by weight in whole poisha. The parts always add up to the amount: what rounding leaves goes to
     * the parts that lost most by it.
     *
     * @param  array<array-key, int>  $weights
     * @return array<array-key, int>
     */
    public static function by(int $amount, array $weights): array
    {
        $all = array_sum($weights);
        if ($all <= 0) {
            return array_map(fn () => 0, $weights);
        }
        $parts = array_map(fn (int $w): int => intdiv($amount * $w, $all), $weights);
        $rest = array_map(fn (int $w): int => ($amount * $w) % $all, $weights);
        arsort($rest);
        foreach (array_slice(array_keys($rest), 0, $amount - array_sum($parts)) as $key) {
            $parts[$key]++;
        }

        return $parts;
    }

    /** A part of 10,000 of an amount, rounded half up. */
    public static function part(int $amount, int $of10000): int
    {
        return intdiv($amount * $of10000 + 5000, 10000);
    }
}
