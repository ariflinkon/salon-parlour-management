<?php

namespace App\Support;

use App\Models\PlatformSetting;
use App\Models\Salon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

/** The settings of the product itself, made by a super admin in the admin of the shop: its name and logo, the message channels, and the help of a computer. */
class Platform
{
    public const PICTURES = ['light', 'dark', 'icon', 'favicon', 'mail', 'app'];

    public const CHANNELS = ['whatsapp', 'sms', 'email', 'share'];

    /** Help from a computer: booking by voice, and a forecast of busy days. */
    public const EXTRAS = ['voice', 'forecast'];

    /** @return array<string, mixed>|null */
    public static function get(string $name): ?array
    {
        return Cache::rememberForever("platform:$name", fn (): array => ['value' => PlatformSetting::find($name)?->value ? json_decode(PlatformSetting::find($name)->value, true) : null])['value'];
    }

    /** @param array<string, mixed>|null $value */
    public static function put(string $name, ?array $value): void
    {
        PlatformSetting::updateOrCreate(['name' => $name], ['value' => json_encode($value, JSON_UNESCAPED_UNICODE)]);
        Cache::forget("platform:$name");
    }

    /** @return array<string, mixed> */
    public static function brand(): array
    {
        return self::face(self::get('brand') ?? []);
    }

    /** What a page needs to wear the brand. `app` is the icon of a phone, always PNG: the admin of the shop draws it. @param array<string, mixed> $kept @return array<string, mixed> */
    public static function face(array $kept): array
    {
        $own = config('salon.brand');
        $files = $kept['pictures'] ?? [];
        // Mail programs show no SVG, so a PNG logo serves for them too.
        $files['mail'] ??= str_ends_with((string) ($files['light'] ?? ''), '.png') ? $files['light'] : null;
        $main = $kept['main'] ?? $own['colours']['main'];
        $name = $kept['name'] ?? $own['name'];
        $english = $kept['name_en'] ?? $own['name_en'];

        return [
            'name' => $name, 'name_en' => $english, 'title' => $kept['title'] ?? $name, 'title_en' => $kept['title_en'] ?? $english,
            'pictures' => collect(self::PICTURES)->mapWithKeys(fn (string $key): array => [$key => isset($files[$key]) ? url('brand/'.$files[$key]) : null])->all() + ['mark' => url('mark/'.strtolower(ltrim($main, '#')).'.svg')],
            'colours' => ['main' => $main, 'accent' => $kept['accent'] ?? $own['colours']['accent'], 'deep' => isset($kept['main']) ? self::darker($main) : $own['colours']['deep']] + $own['colours'],
            'letters' => Look::letters($kept['font'] ?? 'anek', $kept['font_en'] ?? 'anek'),
        ];
    }

    private static function darker(string $colour): string
    {
        return '#'.implode('', array_map(fn (string $part): string => sprintf('%02X', (int) round(hexdec($part) * 0.68)), str_split(ltrim($colour, '#'), 2)));
    }

    // ------------------------------------------------------------------ channels

    /** Sharing by hand is on for everybody. Everything automatic is off until a super admin switches it on. @return array<string, mixed> */
    public static function channels(): array
    {
        $kept = self::get('channels') ?? [];
        $channels = [];
        foreach (self::CHANNELS as $channel) {
            $share = $channel === 'share';
            $one = $kept[$channel] ?? [];
            $channels[$channel] = ['mode' => $one['mode'] ?? ($share ? 'on' : 'off'), 'cost' => (int) ($one['cost'] ?? ['sms' => 35, 'whatsapp' => 100][$channel] ?? 0), 'plans' => []];
            foreach (config('salon.plans') as $plan) {
                $channels[$channel]['plans'][$plan] = ['on' => (bool) ($one['plans'][$plan]['on'] ?? $share), 'quota' => $one['plans'][$plan]['quota'] ?? null];
            }
        }

        return $channels;
    }

    /**
     * What this salon may use now, and how many a month. A channel that is not in the list does not exist for the salon.
     *
     * @return array<string, array{mode: string, quota: ?int, cost: int}>
     */
    public static function allowed(Salon $salon): array
    {
        $plan = $salon->access['plan'] ?? ($salon->is_demo ? 'pro' : null);
        $allowed = [];
        foreach (self::channels() as $name => $channel) {
            // A demo never sends anything by itself.
            if ($channel['mode'] !== 'off' && ($channel['plans'][$plan]['on'] ?? false) && ($name === 'share' || ! $salon->is_demo)) {
                $allowed[$name] = ['mode' => $channel['mode'], 'quota' => $channel['plans'][$plan]['quota'], 'cost' => $channel['cost']];
            }
        }

        return $allowed;
    }

    // ------------------------------------------------------------------ voice and forecast

    /** Off for everybody until a super admin switches them on. @return array<string, array{mode: string, plans: array<string, array{on: bool, quota: ?int}>}> */
    public static function extras(): array
    {
        $kept = self::get('extras') ?? [];

        return collect(self::EXTRAS)->mapWithKeys(fn (string $name): array => [$name => ['mode' => $kept[$name]['mode'] ?? 'off', 'plans' => collect(config('salon.plans'))->mapWithKeys(fn (string $plan): array => [$plan => [
            'on' => (bool) ($kept[$name]['plans'][$plan]['on'] ?? false), 'quota' => $kept[$name]['plans'][$plan]['quota'] ?? null]])->all()]])->all();
    }

    /** What this salon has of it now, with the limit of a month. What is not in the list does not exist for the salon. @return array<string, ?int> */
    public static function helps(Salon $salon): array
    {
        $plan = $salon->access['plan'] ?? ($salon->is_demo ? 'pro' : null);

        // Every sentence that is understood costs money, so visitors of a demo do not get it.
        return collect(self::extras())->filter(fn (array $one, string $name): bool => $one['mode'] === 'on' && ($one['plans'][$plan]['on'] ?? false) && ($name !== 'voice' || (! $salon->is_demo && self::aiKey() !== null)))
            ->map(fn (array $one): ?int => $one['plans'][$plan]['quota'])->all();
    }

    public static function aiKey(): ?string
    {
        $key = self::get('carriers')['ai']['key'] ?? null;

        return $key === null ? null : Crypt::decryptString($key);
    }
}
