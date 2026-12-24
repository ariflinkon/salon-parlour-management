<?php

namespace App\Support;

use Carbon\CarbonInterface;

/** The messages to customers of a salon. The app fills in the same texts for sharing by hand. Always in Bangla: the reader is the customer. */
class Texts
{
    public const ALL = [
        'confirm' => "প্রিয় {name},\n{salon}-এ আপনার বুকিং নিশ্চিত হয়েছে।\nসময়: {time}\nসার্ভিস: {services}{address}\nসময় বদলাতে চাইলে আগে জানাবেন। {phone}",
        'reminder' => "প্রিয় {name},\nমনে করিয়ে দিচ্ছি, {salon}-এ আপনার বুকিং {time}।\nসার্ভিস: {services}{address}\nআসতে না পারলে দয়া করে জানাবেন। {phone}",
        'receipt' => "{salon}\nবিল নং {number}, {date}\n{services}\nমোট: {total}\nপরিশোধ: {paid}{due}\nধন্যবাদ, আবার আসবেন।",
        'due' => "প্রিয় {name},\n{salon}-এ বিল নং {number} ({date}) বাবদ {due_amount} বকেয়া আছে। সুবিধামতো পরিশোধ করলে উপকৃত হব। {phone}",
        'rate' => "প্রিয় {name},\n{salon}-এ আসার জন্য ধন্যবাদ। কাজ কেমন লাগল, এক মিনিটে জানান: {link}",
        'quote' => "প্রিয় {name},\n{salon} থেকে আপনার ব্রাইডাল কোটেশন।\n{events}\nমোট: {total}\nবিস্তারিত ও শর্ত দেখে এখানে সম্মতি দিন: {link}\n{phone}",
        'instalment' => "প্রিয় {name},\n{salon}-এ আপনার ব্রাইডাল বুকিংয়ের হিসাব।\nমোট: {total}\nদিয়েছেন: {paid}\nবাকি: {remaining}{next}\nবিস্তারিত: {link}\n{phone}",
        'gift' => "{to}{salon}-এর একটি গিফট কার্ড আপনার জন্য।\nমূল্য: {value}\nকোড: {code}{until}{message}\nবিল দেওয়ার সময় কোডটি দেখালেই হবে। {phone}",
        'pass' => "প্রিয় {name},\n{salon}-এ আপনার {pass}: বাকি আছে {left}{until}।\nসময় ঠিক করতে ফোন করুন। {phone}",
        'away' => "প্রিয় {name},\nঅনেকদিন {salon}-এ আসা হয়নি। আপনার সুবিধামতো একদিন আসুন।{offer}\nবুকিং: {link}\n{phone}",
        'again' => "প্রিয় {name},\n{day} আপনি {salon}-এ {service} করিয়েছিলেন। আবার করার সময় হয়ে এসেছে।{offer}\nবুকিং: {link}\n{phone}",
        'birthday' => "প্রিয় {name},\n{salon}-এর পক্ষ থেকে জন্মদিনের শুভেচ্ছা।{offer}\nবুকিং: {link}\n{phone}",
        'rental' => "প্রিয় {name},\n{salon} থেকে ভাড়া নেওয়া {items} ফেরত দেওয়ার দিন {day}।{held}\nফেরত দেওয়ার সময় জামানত বুঝে নেবেন। {phone}",
    ];

    /** @param array<string, string> $values */
    public static function fill(string $event, array $values): string
    {
        return trim(preg_replace('/\{[a-z_]+\}/', '', strtr(self::ALL[$event], collect($values)->mapWithKeys(fn (string $value, string $key): array => ['{'.$key.'}' => $value])->all())));
    }

    public static function digits(string|int $text): string
    {
        return strtr((string) $text, ['0' => '০', '1' => '১', '2' => '২', '3' => '৩', '4' => '৪', '5' => '৫', '6' => '৬', '7' => '৭', '8' => '৮', '9' => '৯']);
    }

    /** Bangla digits as 0 to 9. */
    public static function latin(string $text): string
    {
        return trim(strtr($text, ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9']));
    }

    public static function taka(int $poisha): string
    {
        return '৳'.self::digits(self::grouped($poisha));
    }

    /** 1234567.50 as 12,34,567.50 */
    public static function grouped(int $poisha): string
    {
        $whole = (string) intdiv(abs($poisha), 100);
        $head = substr($whole, 0, -3);
        $text = ($head === '' ? '' : preg_replace('/\B(?=(\d{2})+$)/', ',', $head).',').substr($whole, -3);
        $rest = abs($poisha) % 100;

        return ($poisha < 0 ? '-' : '').$text.($rest ? '.'.str_pad((string) $rest, 2, '0', STR_PAD_LEFT) : '');
    }

    public static function time(CarbonInterface $time): string
    {
        return self::digits($time->copy()->locale('bn')->isoFormat('dddd, D MMMM')).', '.self::clock($time);
    }

    public static function clock(CarbonInterface $time): string
    {
        $part = match (true) {
            $time->hour < 4 => 'রাত', $time->hour < 6 => 'ভোর', $time->hour < 12 => 'সকাল', $time->hour < 15 => 'দুপুর', $time->hour < 18 => 'বিকাল', $time->hour < 20 => 'সন্ধ্যা', default => 'রাত',
        };

        return $part.' '.self::digits($time->format('g:i'));
    }
}
