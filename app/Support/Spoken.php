<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/** What can be understood of a sentence without asking anybody. */
class Spoken
{
    private const DIGITS = [
        'শূন্য' => 0, 'শুন্য' => 0, 'জিরো' => 0, 'zero' => 0, 'এক' => 1, 'ওয়ান' => 1, 'one' => 1, 'দুই' => 2, 'টু' => 2, 'two' => 2, 'তিন' => 3, 'থ্রি' => 3, 'three' => 3, 'চার' => 4, 'ফোর' => 4, 'four' => 4,
        'পাঁচ' => 5, 'পাচ' => 5, 'ফাইভ' => 5, 'five' => 5, 'ছয়' => 6, 'সিক্স' => 6, 'six' => 6, 'সাত' => 7, 'সেভেন' => 7, 'seven' => 7, 'আট' => 8, 'এইট' => 8, 'eight' => 8, 'নয়' => 9, 'নাইন' => 9, 'nine' => 9,
    ];

    /** Takes the telephone number out. Any other long row of digits goes too. @return array{0: ?string, 1: string} the number, and the sentence without it */
    public static function phone(string $text): array
    {
        // য় is written in two ways that look the same.
        $text = str_replace(["\u{09DF}", ...mb_str_split('০১২৩৪৫৬৭৮৯')], ["\u{09AF}\u{09BC}", ...range('0', '9')], $text);
        $text = self::figures($text);
        $phone = null;
        $text = preg_replace_callback('/(?<!\d)(?:\+?88[\s-]*)?0[\s-]*1[\s-]*[3-9](?:[\s-]*\d){8}(?!\d)/u', function (array $m) use (&$phone): string {
            $phone ??= substr(preg_replace('/\D/', '', $m[0]), -11);

            return ' ';
        }, $text);
        $text = preg_replace('/\d(?:[\s-]*\d){8,}/u', ' ', $text);

        return [$phone, trim(preg_replace('/\s+/u', ' ', $text))];
    }

    public static function isDay(string $day): bool
    {
        return preg_match('/^\d{4}-\d\d-\d\d$/', $day) === 1 && Carbon::canBeCreatedFromFormat($day, 'Y-m-d') && Carbon::createFromFormat('Y-m-d', $day)->format('Y-m-d') === $day;
    }

    /** Five or more digits said one by one, "শূন্য এক সাত ...", become figures. Fewer are a time or an amount and stay. */
    private static function figures(string $text): string
    {
        $all = [];
        foreach (self::DIGITS as $word => $digit) {
            $all[str_replace("\u{09DF}", "\u{09AF}\u{09BC}", $word)] = $digit;
        }
        $words = preg_split('/([\s,-]+)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        [$out, $row, $raw, $double, $spoken] = ['', '', '', false, false];
        $close = function () use (&$out, &$row, &$raw, &$double, &$spoken): void {
            // A date in figures stays as it was written.
            $out .= $spoken && strlen($row) >= 5 ? " $row " : $raw;
            [$row, $raw, $double, $spoken] = ['', '', false, false];
        };
        foreach (array_chunk($words, 2) as $pair) {
            [$word, $gap] = $pair + [1 => ''];
            $low = mb_strtolower($word);
            if (in_array($low, ['ডাবল', 'ডবল', 'double'], true)) {
                $double = true;
                $raw .= $word.$gap;
            } elseif (isset($all[$low]) || ($low !== '' && ctype_digit($low))) {
                $row .= str_repeat((string) ($all[$low] ?? $low), $double ? 2 : 1);
                $double = false;
                $spoken = $spoken || isset($all[$low]);
                $raw .= $word.$gap;
                // A whole number; what follows is something else.
                strlen($row) === 11 && str_starts_with($row, '01') && $close();
            } else {
                $close();
                $out .= $word.$gap;
            }
        }
        $close();

        return $out;
    }
}
