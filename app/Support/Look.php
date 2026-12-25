<?php

namespace App\Support;

/** What a super admin can choose for the look of the product: ready pairs of colours, and letters for Bangla and English apart. */
class Look
{
    /** White words stand on both colours. None is red, amber or green: those say how a booking stands. */
    public const THEMES = [
        ['name' => 'Berry', 'main' => '#6B1F3D', 'accent' => '#A5553B'], ['name' => 'Plum', 'main' => '#5B2A5E', 'accent' => '#A0487A'],
        ['name' => 'Rosewood', 'main' => '#7A2E3A', 'accent' => '#8A5A44'], ['name' => 'Violet', 'main' => '#4B3A8C', 'accent' => '#9A4F8E'],
        ['name' => 'Deep teal', 'main' => '#0B4F4A', 'accent' => '#8F5B3E'], ['name' => 'Night blue', 'main' => '#1F3A5F', 'accent' => '#A5553B'],
        ['name' => 'Cocoa', 'main' => '#4E342E', 'accent' => '#A04F5E'], ['name' => 'Charcoal', 'main' => '#33323A', 'accent' => '#9C4A66'],
    ];

    /** Name for the admin, family, file in public/brand-fonts. The first one is built into the pages and the phone app. */
    public const FONTS = [
        'bn' => ['anek' => ['Anek Bangla', 'Anek Bangla', 'anek-bangla-bengali'], 'noto' => ['Noto Sans Bengali', 'Noto Sans Bengali', 'noto-sans-bengali-bengali'], 'baloo' => ['Baloo Da 2', 'Baloo Da 2', 'baloo-da-2-bengali'], 'serif' => ['Noto Serif Bengali', 'Noto Serif Bengali', 'noto-serif-bengali-bengali']],
        'en' => ['anek' => ['Anek', 'Anek Latin', 'anek-bangla-latin'], 'inter' => ['Inter', 'Inter', 'inter-latin'], 'source' => ['Source Sans 3', 'Source Sans 3', 'source-sans-3-latin'], 'atkinson' => ['Atkinson Hyperlegible Next', 'Atkinson Hyperlegible Next', 'atkinson-hyperlegible-next-latin']],
    ];

    private const RANGES = ['bn' => 'U+0951-0952, U+0964-0965, U+0980-09FE, U+200C-200D, U+20B9, U+25CC', 'en' => 'U+0000-00FF, U+2010-2027, U+2030-205E, U+2190-2193, U+2212'];

    /** @return array<string, string> key and name, for a list to choose from */
    public static function names(string $language): array
    {
        return array_map(fn (array $font): string => $font[0], self::FONTS[$language]);
    }

    /** @return array<string, string> key and address, for the preview */
    public static function files(string $language): array
    {
        return array_map(fn (array $font): string => url("brand-fonts/$font[2]-wght-normal.woff2"), self::FONTS[$language]);
    }

    /** What a page loads for the chosen letters; null when they are the built-in ones. @return array{stack: string, faces: list<array{family: string, url: string, range: string}>}|null */
    public static function letters(string $bn, string $en): ?array
    {
        if ($bn === 'anek' && $en === 'anek') {
            return null;
        }
        $chosen = ['en' => self::FONTS['en'][$en] ?? self::FONTS['en']['anek'], 'bn' => self::FONTS['bn'][$bn] ?? self::FONTS['bn']['anek']];

        return ['stack' => "'{$chosen['en'][1]}', '{$chosen['bn'][1]}'", 'faces' => array_values(array_map(fn (string $language, array $font): array => ['family' => $font[1], 'url' => url("brand-fonts/$font[2]-wght-normal.woff2"), 'range' => self::RANGES[$language]], array_keys($chosen), $chosen))];
    }

    /** How well one colour is read on another, as WCAG counts it: from 1 to 21, and words need 4.5. */
    public static function contrast(string $a, string $b): float
    {
        $light = function (string $colour): float {
            $parts = array_map(function (string $part): float {
                $c = hexdec($part) / 255;

                return $c <= 0.04045 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
            }, str_split(ltrim($colour, '#'), 2));

            return 0.2126 * $parts[0] + 0.7152 * $parts[1] + 0.0722 * $parts[2];
        };
        [$x, $y] = [$light($a), $light($b)];

        return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
    }
}
