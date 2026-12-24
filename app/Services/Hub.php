<?php

namespace App\Services;

use App\Models\Salon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/** The shop: whose account it is and what they bought. Every call between the two servers is signed with a shared secret. */
class Hub
{
    public function ready(): bool
    {
        return filled(config('salon.hub.secret'));
    }

    public function url(string $path): string
    {
        return rtrim((string) config('salon.hub.url'), '/').'/'.ltrim($path, '/');
    }

    /** A page of the shop about this product: start, open, plans. @param array<string, string> $query */
    public function page(string $name, array $query = []): string
    {
        return $this->url('tools/'.config('salon.code')."/$name").($query ? '?'.http_build_query($query) : '');
    }

    /** Signs out there too. */
    public function closeUrl(int $user): string
    {
        $time = (string) time();

        return $this->page('close', ['time' => $time, 'signature' => self::signature('tool-to-site', "close/$user", $time, '')]);
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    public function call(string $name, array $data, int $seconds = 8): array
    {
        if (! $this->ready()) {
            throw new RuntimeException('SALON_TOOL_SECRET is not set.');
        }
        $path = '/api/tools/'.config('salon.code')."/$name";
        $body = json_encode((object) $data, JSON_UNESCAPED_UNICODE);
        $time = (string) time();
        $answer = Http::timeout($seconds)->connectTimeout(3)->acceptJson()->withHeaders(['X-GX-Timestamp' => $time, 'X-GX-Signature' => self::signature('tool-to-site', $path, $time, $body)])
            ->withBody($body, 'application/json')->post($this->url($path))->throw()->json();

        return is_array($answer) ? $answer : throw new RuntimeException('The shop gave an unreadable answer.');
    }

    public function verify(Request $request): bool
    {
        $time = (string) $request->header('X-GX-Timestamp');

        return $this->ready() && ctype_digit($time) && abs(time() - (int) $time) <= 60
            && hash_equals(self::signature('site-to-tool', '/'.$request->path(), $time, $request->getContent()), strtolower((string) $request->header('X-GX-Signature')));
    }

    public static function signature(string $direction, string $path, string $time, string $body): string
    {
        return hash_hmac('sha256', implode("\n", [$direction, $path, $time, hash('sha256', $body)]), (string) config('salon.hub.secret'));
    }

    /** Asks for the package again when what we know is old. A silent shop changes nothing. */
    public function refresh(Salon $salon): void
    {
        if ($salon->is_demo || $salon->hub_user_id === null || ! $this->ready() || $salon->access_checked_at?->gt(now()->subMinutes((int) config('salon.hub.fresh_minutes')))) {
            return;
        }
        try {
            $answer = $this->call('access', ['user' => $salon->hub_user_id], 4);
            $salon->update(['access' => $answer['access'] ?? null, 'access_checked_at' => now()]);
        } catch (Throwable $e) {
            Log::info('The shop did not tell the package: '.$e->getMessage());
            // Not asked again on every click while it is silent. A package that ended in the meantime ends here too.
            $salon->update(['access' => self::aged($salon->access), 'access_checked_at' => now()->subMinutes((int) config('salon.hub.fresh_minutes') - 3)]);
        }
    }

    /** @param array<string, mixed>|null $access @return array<string, mixed>|null */
    private static function aged(?array $access): ?array
    {
        if ($access !== null && in_array($access['status'] ?? null, ['active', 'grace'], true) && ($access['ends_at'] ?? null) !== null && $access['ends_at'] < time()) {
            $access['status'] = ($access['grace_until'] ?? 0) > time() ? 'grace' : 'expired';
        }

        return $access;
    }
}
