<?php

namespace App\Support;

use App\Models\PlatformSetting;
use App\Models\Salon;
use Illuminate\Support\Facades\Cache;

/** The settings of the product itself, made by a super admin in the admin of the shop: its name and logo, and the message channels. */
class Platform
{
    public const PICTURES = ['light', 'dark', 'icon', 'favicon', 'mail'];

    public const CHANNELS = ['whatsapp', 'sms', 'email', 'share'];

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

    /** @return array{name: string, name_en: string, pictures: array<string, ?string>, colours: array<string, string>} */
    public static function brand(): array
    {
        return self::face(self::get('brand') ?? []);
    }

    /** @param array<string, mixed> $kept @return array{name: string, name_en: string, pictures: array<string, ?string>, colours: array<string, string>} */
    public static function face(array $kept): array
    {
        $own = config('salon.brand');
        $files = $kept['pictures'] ?? [];
        // Mail programs show no SVG, so a PNG logo serves for them too.
        $files['mail'] ??= str_ends_with((string) ($files['light'] ?? ''), '.png') ? $files['light'] : null;

        return [
            'name' => $kept['name'] ?? $own['name'], 'name_en' => $kept['name_en'] ?? $own['name_en'],
            'pictures' => collect(self::PICTURES)->mapWithKeys(fn (string $key): array => [$key => isset($files[$key]) ? url('brand/'.$files[$key]) : null])->all(),
            'colours' => ['main' => $kept['main'] ?? $own['colours']['main'], 'deep' => isset($kept['main']) ? self::darker($kept['main']) : $own['colours']['deep']] + $own['colours'],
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
}
