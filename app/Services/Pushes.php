<?php

namespace App\Services;

use App\Models\PushSub;
use App\Support\Platform;
use App\Support\Tenant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Jose\Component\Core\AlgorithmManager;
use Jose\Component\KeyManagement\JWKFactory;
use Jose\Component\Signature\Algorithm\ES256;
use Jose\Component\Signature\Algorithm\RS256;
use Jose\Component\Signature\JWSBuilder;
use Jose\Component\Signature\Serializer\CompactSerializer;
use Minishlink\WebPush\ContentEncoding;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\VAPID;
use Minishlink\WebPush\WebPush;
use Psr\Log\NullLogger;
use RuntimeException;
use Throwable;

/**
 * Notifications on browsers and phones whose people allowed them. They show on a locked screen, so they carry no name or number of a customer.
 * Browsers need nothing set up. The Android app needs a key of Firebase and the iPhone app one of Apple (config/salon.php); without a key the app does not offer it.
 */
class Pushes
{
    /** Only these take messages for browsers, so that no other server can be made to be called. */
    public const HOSTS = '/^https:\/\/([a-z0-9-]+\.)*(googleapis\.com|push\.services\.mozilla\.com|notify\.windows\.com|push\.apple\.com)\//';

    /** The key of this installation: browsers accept messages only from whoever has it. @return array{publicKey: string, privateKey: string} */
    public static function keys(): array
    {
        $keys = Platform::get('push');
        if ($keys === null) {
            Platform::put('push', $keys = VAPID::createVapidKeys());
        }

        return $keys;
    }

    public static function ready(string $kind): bool
    {
        return match ($kind) {
            'web' => true,
            'fcm' => is_file((string) config('salon.push.fcm_file')),
            'apns' => is_file((string) config('salon.push.apns_file')) && filled(config('salon.push.apns_key')) && filled(config('salon.push.apns_team')),
        };
    }

    /**
     * After the answer, so that nobody at the counter waits for it, and only when the change was really saved.
     *
     * @param  Collection<int, int>|list<int>  $members
     */
    public static function later(Collection|array $members, string $title, string $text, string $path, string $tag): void
    {
        $salon = Tenant::salon();
        if (collect($members)->isEmpty() || $salon->is_demo) {
            return;
        }
        DB::afterCommit(fn () => app()->runningUnitTests() && ! config('salon.push_in_tests') ? null : app()->terminating(fn () => rescue(fn () => Tenant::for($salon, fn () => self::send($members, $title, $text, $path, $tag)))));
    }

    /** @param Collection<int, int>|list<int> $members */
    public static function send(Collection|array $members, string $title, string $text, string $path, string $tag): void
    {
        $subs = PushSub::whereIn('member_id', $members)->get()->groupBy('kind');
        foreach (['web' => self::web(...), 'fcm' => self::fcm(...), 'apns' => self::apns(...)] as $kind => $go) {
            if (isset($subs[$kind]) && self::ready($kind)) {
                try {
                    $gone = $go($subs[$kind], $title, $text, $path, $tag);
                    $gone && PushSub::whereKey($gone)->delete();
                } catch (Throwable $e) {
                    Log::warning("A notification could not be sent ($kind): ".$e->getMessage());
                }
            }
        }
    }

    /** @return list<int> the ones that are no more */
    private static function web(Collection $subs, string $title, string $text, string $path, string $tag): array
    {
        $gone = [];
        $push = new WebPush(['VAPID' => ['subject' => (string) config('app.url')] + self::keys()], ['TTL' => 86400, 'urgency' => 'high'], app()->bound('push.client') ? app('push.client') : null, logger: new NullLogger);
        foreach ($subs as $sub) {
            $push->queueNotification(new Subscription($sub->endpoint, $sub->key, $sub->auth, ContentEncoding::aes128gcm), json_encode(['title' => $title, 'text' => $text, 'url' => url($path), 'tag' => $tag], JSON_UNESCAPED_UNICODE));
        }
        foreach ($push->flush() as $report) {
            $report->isSubscriptionExpired() && $gone[] = $subs->firstWhere('endpoint', $report->getEndpoint())->id;
        }

        return $gone;
    }

    /** @return list<int> */
    private static function fcm(Collection $subs, string $title, string $text, string $path, string $tag): array
    {
        $account = json_decode((string) file_get_contents(config('salon.push.fcm_file')), true);
        $token = Cache::remember('push:fcm', 3000, fn (): string => Http::asForm()->timeout(8)->post('https://oauth2.googleapis.com/token', ['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => self::sign(new RS256, $account['private_key'], ['alg' => 'RS256', 'typ' => 'JWT'], ['iss' => $account['client_email'], 'scope' => 'https://www.googleapis.com/auth/firebase.messaging', 'aud' => 'https://oauth2.googleapis.com/token', 'iat' => time(), 'exp' => time() + 3600])])
            ->throw()->json('access_token') ?? throw new RuntimeException('Google gave no token.'));
        $gone = [];
        foreach ($subs as $sub) {
            $answer = Http::withToken($token)->timeout(8)->post("https://fcm.googleapis.com/v1/projects/{$account['project_id']}/messages:send", ['message' => ['token' => $sub->endpoint, 'notification' => ['title' => $title, 'body' => $text],
                'data' => ['path' => $path], 'android' => ['priority' => 'HIGH', 'ttl' => '86400s', 'collapse_key' => $tag, 'notification' => ['tag' => $tag, 'channel_id' => 'salon']]]]);
            if ($answer->status() === 404) {
                $gone[] = $sub->id;
            } elseif ($answer->failed()) {
                Log::warning('Firebase refused a notification: '.$answer->status().' '.$answer->json('error.status'));
            }
        }

        return $gone;
    }

    /** @return list<int> */
    private static function apns(Collection $subs, string $title, string $text, string $path, string $tag): array
    {
        // Apple wants the same token for at least twenty minutes, and none older than an hour.
        $token = Cache::remember('push:apns', 2400, fn (): string => self::sign(new ES256, (string) file_get_contents(config('salon.push.apns_file')), ['alg' => 'ES256', 'kid' => config('salon.push.apns_key')], ['iss' => config('salon.push.apns_team'), 'iat' => time()]));
        $host = config('salon.push.apns_sandbox') ? 'api.sandbox.push.apple.com' : 'api.push.apple.com';
        $gone = [];
        foreach ($subs as $sub) {
            $answer = Http::withToken($token)->withOptions(['version' => 2.0])->timeout(8)->withHeaders(['apns-topic' => config('salon.app.id'), 'apns-push-type' => 'alert', 'apns-priority' => '10', 'apns-expiration' => (string) (time() + 86400), 'apns-collapse-id' => substr($tag, 0, 64)])
                ->post("https://$host/3/device/{$sub->endpoint}", ['aps' => ['alert' => ['title' => $title, 'body' => $text], 'sound' => 'default'], 'path' => $path]);
            if ($answer->status() === 410 || $answer->json('reason') === 'BadDeviceToken') {
                $gone[] = $sub->id;
            } elseif ($answer->failed()) {
                Log::warning('Apple refused a notification: '.$answer->status().' '.$answer->json('reason'));
            }
        }

        return $gone;
    }

    /** @param array<string, mixed> $head @param array<string, mixed> $body */
    private static function sign(object $how, string $key, array $head, array $body): string
    {
        $made = (new JWSBuilder(new AlgorithmManager([$how])))->create()->withPayload(json_encode($body, JSON_UNESCAPED_SLASHES))->addSignature(JWKFactory::createFromKey($key), $head)->build();

        return (new CompactSerializer)->serialize($made, 0);
    }
}
