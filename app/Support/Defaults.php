<?php

namespace App\Support;

/** What a new salon starts with. The owner changes all of it in Settings. */
class Defaults
{
    public const KINDS = ['ladies', 'gents', 'unisex', 'spa', 'bridal', 'artist'];

    public const SETTINGS = [
        'receipt_size' => '80',                                     // 58, 80 or a4
        'receipt_note' => null,
        'discount_limit' => ['reception' => 1000, 'manager' => 3000], // of 10,000, against the price list; the owner has none
        'online' => true,                                           // the booking page takes requests
        'online_prices' => true,
        'online_staff' => true,                                     // a visitor may choose a person by first name
        'online_days' => 30,
        'online_notice' => 60,                                      // minutes between asking and the earliest time
        'online_note' => null,
        'deposit' => 0,                                             // poisha asked in advance for an online booking; 0 for none
        'wallets' => ['bkash' => null, 'nagad' => null, 'qr' => null],
        'bridal_per_day' => 3,                                      // brides on one day; null for no limit
        'bridal_advance' => 4000,                                   // of 10,000: the first instalment that is proposed
        'quote_days' => 7,                                          // how long the prices of a quotation stand
        'bridal_terms' => [
            'cancel' => 'বিয়ের ১৫ দিনের কম আগে বাতিল করলে অগ্রিমের টাকা ফেরত হবে না।',
            'change' => 'তারিখ বদলাতে চাইলে অন্তত ১০ দিন আগে জানাতে হবে। নতুন তারিখ খালি থাকলে একবার বিনা খরচে বদলানো যাবে।',
            'refund' => '১৫ দিনের বেশি আগে বাতিল করলে অগ্রিমের অর্ধেক ৭ দিনের মধ্যে ফেরত দেওয়া হবে।',
        ],
        'bridal_checks' => ['ট্রায়ালের ছবি ও পছন্দ মিলিয়ে দেখা', 'গয়না ও ওড়নার পিন গুছিয়ে রাখা', 'মেকআপ কিট ও ব্রাশ পরিষ্কার', 'আগের দিন কনেকে ফোন করা', 'শাড়ি বা লেহেঙ্গা আয়রন করা আছে কি না জানা'],
        'home_kit' => ['মেকআপ কিট', 'ব্রাশ সেট', 'হেয়ার ড্রায়ার ও আয়রন', 'রিং লাইট', 'এক্সটেনশন কর্ড', 'তোয়ালে ও কেপ'],
        'home_contact' => ['name' => null, 'phone' => null],        // whom staff call when something happens at a home
        'commission_on' => 'net',                                   // net: of what is left after the discount; gross: before it
        'clock' => 'counter',                                       // where staff say that they came: counter, any (also on their own phone) or off
        'manager_pay' => false,                                     // whether a manager sees and settles the wages
        'overuse' => 2000,                                          // of 10,000: so much more than the recipe needs a reason
        'expiry_days' => 30,                                        // so long before it expires a batch is pointed out
        'vat' => ['on' => false, 'rate' => 1500, 'inside' => false, 'bin' => null], // rate of 10,000; inside: the prices have it in them already
        'points' => ['on' => false, 'per' => 10000, 'refer' => 100, 'referred' => 50], // one point for so much poisha; a point is worth one taka
        'topups' => [],                                             // [{"from": poisha, "points": 500}]: a present for paying in advance
        'gift_months' => 12,                                        // how long a gift card is good; 0 for ever
        'away_days' => 60,                                          // after so many days somebody "has not come for long"
        'alerts' => ['void' => true, 'refund' => true, 'discount' => 2000, 'cash' => 10000], // what the owner is told: discount of 10,000 and cash in poisha from which on, null for never
        'step' => 15,                                               // minutes between the times offered
    ];

    /** What a salon usually pays for: Bangla and English. */
    public const EXPENSES = [['দোকান ভাড়া', 'Rent'], ['বিদ্যুৎ বিল', 'Electricity'], ['পানি ও গ্যাস', 'Water and gas'], ['ইন্টারনেট ও ফোন', 'Internet and phone'], ['চা-নাস্তা', 'Tea and snacks'], ['পরিষ্কার ও লন্ড্রি', 'Cleaning and laundry'],
        ['মেরামত', 'Repairs'], ['প্রচার', 'Advertising'], ['যাতায়াত', 'Transport'], ['লাইসেন্স ও সরকারি ফি', 'Licences and fees'], ['অন্যান্য', 'Other']];

    /** @return array<int, array{from: int, to: int}> 10 in the morning to 9 in the evening, every day */
    public static function hours(): array
    {
        return array_fill(0, 7, ['from' => 600, 'to' => 1260]);
    }

    /**
     * Ready lists of services: category => list of [Bangla, English, minutes of work, waiting, finishing, place, price by].
     * Prices stay empty; the salon fills them in.
     *
     * @return array<string, array{en: string, services: list<array{0: string, 1: string, 2: int, 3: int, 4: int, 5: string, 6: string}>}>
     */
    public static function services(string $kind): array
    {
        $ladies = [
            'চুল কাটা ও স্টাইল' => ['en' => 'Hair cut and style', 'services' => [
                ['চুল কাটা', 'Hair cut', 40, 0, 0, 'chair', 'both'], ['ব্লো ড্রাই', 'Blow dry', 30, 0, 0, 'chair', 'length'], ['চুল আয়রন', 'Hair ironing', 40, 0, 0, 'chair', 'length'],
                ['হেয়ার স্পা', 'Hair spa', 30, 20, 20, 'chair', 'length'], ['খোঁপা ও হেয়ারস্টাইল', 'Bun and hairstyle', 45, 0, 0, 'chair', 'level'], ['তেল ম্যাসাজ', 'Oil massage', 30, 0, 0, 'chair', 'one'],
            ]],
            'রঙ ও কেমিক্যাল' => ['en' => 'Colour and chemical', 'services' => [
                ['ফুল হেয়ার কালার', 'Full hair colour', 45, 40, 30, 'chair', 'length'], ['রুট টাচ-আপ', 'Root touch-up', 30, 35, 20, 'chair', 'one'], ['হাইলাইট', 'Highlights', 75, 40, 35, 'chair', 'length'],
                ['রিবন্ডিং', 'Rebonding', 120, 40, 80, 'chair', 'length'], ['কেরাটিন ট্রিটমেন্ট', 'Keratin treatment', 90, 30, 45, 'chair', 'length'], ['মেহেদি প্যাক', 'Henna pack', 20, 60, 15, 'chair', 'one'],
            ]],
            'ফেসিয়াল ও ত্বক' => ['en' => 'Facial and skin', 'services' => [
                ['ক্লিনজিং ফেসিয়াল', 'Cleansing facial', 60, 0, 0, 'room', 'one'], ['গোল্ড ফেসিয়াল', 'Gold facial', 75, 0, 0, 'room', 'one'], ['হাইড্রা ফেসিয়াল', 'Hydra facial', 60, 0, 0, 'room', 'one'], ['ফেয়ার পলিশ', 'Fair polish', 45, 0, 0, 'room', 'one'],
            ]],
            'থ্রেডিং ও ওয়াক্সিং' => ['en' => 'Threading and waxing', 'services' => [
                ['ভ্রু থ্রেডিং', 'Eyebrow threading', 10, 0, 0, 'chair', 'one'], ['আপার লিপ', 'Upper lip', 5, 0, 0, 'chair', 'one'], ['ফুল ফেস থ্রেডিং', 'Full face threading', 25, 0, 0, 'chair', 'one'],
                ['হাত ওয়াক্সিং', 'Arm waxing', 30, 0, 0, 'room', 'one'], ['পা ওয়াক্সিং', 'Leg waxing', 40, 0, 0, 'room', 'one'],
            ]],
            'হাত ও পা' => ['en' => 'Hands and feet', 'services' => [['ম্যানিকিউর', 'Manicure', 40, 0, 0, 'chair', 'one'], ['পেডিকিউর', 'Pedicure', 50, 0, 0, 'chair', 'one'], ['নেইল এক্সটেনশন', 'Nail extension', 90, 0, 0, 'chair', 'level']]],
            'মেকআপ' => ['en' => 'Make-up', 'services' => [['পার্টি মেকআপ', 'Party make-up', 75, 0, 0, 'chair', 'level'], ['হালকা মেকআপ', 'Light make-up', 45, 0, 0, 'chair', 'level'], ['শাড়ি পরানো', 'Saree draping', 20, 0, 0, 'none', 'one'], ['হিজাব সেটিং', 'Hijab setting', 20, 0, 0, 'chair', 'one'], ['মেহেদি পরানো', 'Henna design', 60, 0, 0, 'chair', 'level']]],
        ];
        $gents = [
            'চুল' => ['en' => 'Hair', 'services' => [['চুল কাটা', 'Hair cut', 30, 0, 0, 'chair', 'level'], ['বাচ্চাদের চুল কাটা', 'Kids hair cut', 25, 0, 0, 'chair', 'one'], ['চুল ধোয়া ও সেট', 'Wash and set', 15, 0, 0, 'chair', 'one'], ['হেয়ার স্পা', 'Hair spa', 25, 15, 15, 'chair', 'one']]],
            'দাড়ি ও শেভ' => ['en' => 'Beard and shave', 'services' => [['শেভ', 'Shave', 15, 0, 0, 'chair', 'one'], ['দাড়ি ট্রিম ও শেপ', 'Beard trim and shape', 20, 0, 0, 'chair', 'level'], ['চুল ও দাড়ি একসাথে', 'Hair and beard', 45, 0, 0, 'chair', 'level']]],
            'রঙ' => ['en' => 'Colour', 'services' => [['চুলের কালার', 'Hair colour', 20, 25, 15, 'chair', 'one'], ['দাড়ির কালার', 'Beard colour', 10, 15, 10, 'chair', 'one']]],
            'ফেসিয়াল ও ম্যাসাজ' => ['en' => 'Facial and massage', 'services' => [['ফেসিয়াল', 'Facial', 45, 0, 0, 'chair', 'one'], ['ফেস ওয়াশ ও স্ক্রাব', 'Face wash and scrub', 20, 0, 0, 'chair', 'one'], ['হেড ম্যাসাজ', 'Head massage', 15, 0, 0, 'chair', 'one'], ['বডি ম্যাসাজ', 'Body massage', 45, 0, 0, 'room', 'one']]],
        ];
        $spa = [
            'ম্যাসাজ' => ['en' => 'Massage', 'services' => [['রিলাক্সিং ম্যাসাজ', 'Relaxing massage', 60, 0, 0, 'room', 'level'], ['ডিপ টিস্যু ম্যাসাজ', 'Deep tissue massage', 60, 0, 0, 'room', 'level'], ['হট স্টোন', 'Hot stone', 75, 0, 0, 'room', 'one'], ['ফুট রিফ্লেক্সোলজি', 'Foot reflexology', 45, 0, 0, 'chair', 'one'], ['হেড ও শোল্ডার ম্যাসাজ', 'Head and shoulder massage', 30, 0, 0, 'chair', 'one']]],
            'বডি কেয়ার' => ['en' => 'Body care', 'services' => [['বডি স্ক্রাব', 'Body scrub', 45, 0, 0, 'room', 'one'], ['বডি র‍্যাপ', 'Body wrap', 25, 30, 15, 'room', 'one'], ['স্টিম বাথ', 'Steam bath', 30, 0, 0, 'room', 'one']]],
            'ফেসিয়াল ও ত্বক' => $ladies['ফেসিয়াল ও ত্বক'], 'হাত ও পা' => $ladies['হাত ও পা'],
        ];
        $bridal = [
            'ব্রাইডাল মেকআপ' => ['en' => 'Bridal make-up', 'services' => [['বিয়ের মেকআপ', 'Wedding make-up', 180, 0, 0, 'chair', 'level'], ['বউভাতের মেকআপ', 'Reception make-up', 150, 0, 0, 'chair', 'level'], ['হলুদের মেকআপ', 'Holud make-up', 120, 0, 0, 'chair', 'level'], ['আকদের মেকআপ', 'Akd make-up', 120, 0, 0, 'chair', 'level'], ['ট্রায়াল মেকআপ', 'Trial make-up', 90, 0, 0, 'chair', 'one'], ['বরের সাজ', 'Groom styling', 60, 0, 0, 'chair', 'one']]],
            'মেকআপ' => $ladies['মেকআপ'], 'ফেসিয়াল ও ত্বক' => $ladies['ফেসিয়াল ও ত্বক'],
        ];

        return match ($kind) {
            'gents' => $gents,
            'spa' => $spa,
            'bridal' => $bridal,
            'artist' => ['ব্রাইডাল মেকআপ' => $bridal['ব্রাইডাল মেকআপ'], 'মেকআপ' => $ladies['মেকআপ']],
            'unisex' => $ladies + ['জেন্টস চুল' => ['en' => 'Gents hair'] + $gents['চুল'], 'দাড়ি ও শেভ' => $gents['দাড়ি ও শেভ']],
            default => $ladies,
        };
    }

    /** Chairs and rooms to start with: [name, kind]. @return list<array{0: string, 1: string}> */
    public static function places(string $kind): array
    {
        return match ($kind) {
            'spa' => [['রুম ১', 'room'], ['রুম ২', 'room'], ['চেয়ার ১', 'chair']],
            'gents' => [['চেয়ার ১', 'chair'], ['চেয়ার ২', 'chair'], ['চেয়ার ৩', 'chair'], ['রুম ১', 'room']],
            'artist' => [['চেয়ার ১', 'chair']],
            default => [['চেয়ার ১', 'chair'], ['চেয়ার ২', 'chair'], ['চেয়ার ৩', 'chair'], ['ফেসিয়াল রুম', 'room']],
        };
    }
}
