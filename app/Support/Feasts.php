<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/** Days before which parlours and salons are usually fuller than on other days. Those that go by the moon can be a day off. */
class Feasts
{
    /** month-day => name, name in English, from how many days before */
    private const FIXED = [
        '02-14' => ['পহেলা ফাল্গুন ও ভালোবাসা দিবস', 'Pohela Falgun and Valentine\'s Day', 3], '04-14' => ['পহেলা বৈশাখ', 'Pohela Boishakh', 4],
        '12-16' => ['বিজয় দিবস', 'Victory Day', 2], '12-25' => ['বড়দিন', 'Christmas', 2], '12-31' => ['থার্টি ফার্স্ট', 'New Year\'s Eve', 2],
    ];

    /** The next feast this day is close to. @return array{name: string, name_en: string, in: int, moon: bool}|null */
    public static function near(Carbon $day): ?array
    {
        $day = $day->copy()->startOfDay();
        $close = [];
        foreach ([$day->year, $day->year + 1] as $year) {
            foreach (self::FIXED as $date => [$bn, $en, $before]) {
                $close[] = [Carbon::parse("$year-$date"), $bn, $en, $before, false];
            }
        }
        // The reckoned Islamic calendar; what is seen of the moon in Bangladesh decides.
        $about = (int) floor(($day->year + ($day->dayOfYear / 365) - 621.57) * 1.030684);
        foreach ([$about - 1, $about, $about + 1] as $year) {
            $close[] = [self::islamic($year, 10, 1), 'ঈদুল ফিতর', 'Eid al-Fitr', 10, true];
            $close[] = [self::islamic($year, 12, 10), 'ঈদুল আজহা', 'Eid al-Adha', 7, true];
        }
        $found = collect($close)->map(fn (array $f): array => ['name' => $f[1], 'name_en' => $f[2], 'in' => (int) $day->diffInDays($f[0], false), 'moon' => $f[4], 'before' => $f[3]])
            ->filter(fn (array $f): bool => $f['in'] >= 0 && $f['in'] <= $f['before'])->sortBy('in')->first();

        return $found === null ? null : array_diff_key($found, ['before' => 1]);
    }

    public static function islamic(int $year, int $month, int $day): Carbon
    {
        $julian = $day + (int) ceil(29.5 * ($month - 1)) + ($year - 1) * 354 + intdiv(3 + 11 * $year, 30) + 1948439;

        return Carbon::parse('1970-01-01')->addDays($julian - 2440588);
    }
}
