<?php

namespace App\Services;

use App\Models\Bill;
use App\Models\Member;
use App\Models\Notice;
use App\Models\PushSub;
use App\Support\Platform;
use App\Support\Tenant;
use App\Support\Texts;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Minishlink\WebPush\ContentEncoding;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\VAPID;
use Minishlink\WebPush\WebPush;
use Psr\Log\NullLogger;
use Throwable;

/** Tells the owner what somebody else did: voids, refunds, large discounts and cash that does not match. In the app, and on the phone when they allowed it. */
class Notices
{
    /** Only these take messages for browsers, so that no other server can be made to be called. */
    public const HOSTS = '/^https:\/\/([a-z0-9-]+\.)*(googleapis\.com|push\.services\.mozilla\.com|notify\.windows\.com|push\.apple\.com)\//';

    /** @param array<string, mixed> $data */
    public static function tell(string $kind, array $data): void
    {
        $me = Tenant::member();
        if ($me?->role === 'owner') {
            return;                                                 // they know what they did themselves
        }
        $notice = Notice::create(['branch_id' => Tenant::branch()->id, 'kind' => $kind, 'data' => $data, 'member_id' => $me?->id]);
        $salon = Tenant::salon();
        // After the answer, so that nobody at the counter waits for it, and only when the change was really saved.
        DB::afterCommit(fn () => app()->runningUnitTests() && ! config('salon.push_in_tests') ? null : app()->terminating(fn () => rescue(fn () => Tenant::for($salon, fn () => self::push($notice)))));
    }

    /** A discount somebody gave, against the prices of the list. */
    public static function discount(Bill $bill, int $given): void
    {
        $from = Tenant::salon()->setting('alerts')['discount'] ?? null;
        if ($from !== null && $given > 0 && $bill->list_total > 0 && $given * 10000 >= $from * $bill->list_total) {
            self::tell('discount', ['bill_id' => $bill->id, 'number' => $bill->number, 'amount' => $given, 'of' => $bill->list_total, 'reason' => $bill->discount_reason]);
        }
    }

    /** @return array{0: string, 1: string} title and text, in Bangla */
    public static function words(Notice $notice): array
    {
        [$d, $who] = [$notice->data, $notice->member?->name ?? ''];
        $why = isset($d['reason']) ? ' কারণ: '.$d['reason'] : '';

        return match ($notice->kind) {
            'void' => ['বিল বাতিল হয়েছে', $who.' বিল #'.Texts::digits($d['number']).' বাতিল করেছেন, '.Texts::taka($d['amount']).'।'.$why],
            'refund' => ['টাকা ফেরত দেওয়া হয়েছে', $who.' বিল #'.Texts::digits($d['number']).' থেকে '.Texts::taka($d['amount']).' ফেরত দিয়েছেন।'.$why],
            'discount' => ['বড় ছাড় দেওয়া হয়েছে', $who.' বিল #'.Texts::digits($d['number']).'-এ '.Texts::taka($d['of']).'-এর ওপর '.Texts::taka($d['amount']).' ছাড় দিয়েছেন।'.$why],
            'cash' => ['ক্যাশ মেলেনি', $who.' ক্যাশ গুনে '.Texts::taka(abs($d['diff'])).($d['diff'] < 0 ? ' কম' : ' বেশি').' পেয়েছেন।'],
            'expense' => ['খরচ বাতিল হয়েছে', $who.' '.Texts::taka($d['amount']).' খরচ বাতিল করেছেন।'.$why],
            default => ['নোটিশ', $who],
        };
    }

    // ------------------------------------------------------------------ the phone

    /** The key of this installation: browsers accept messages only from whoever has it. @return array{publicKey: string, privateKey: string} */
    public static function keys(): array
    {
        $keys = Platform::get('push');
        if ($keys === null) {
            Platform::put('push', $keys = VAPID::createVapidKeys());
        }

        return $keys;
    }

    public static function push(Notice $notice): void
    {
        $subs = PushSub::whereIn('member_id', Member::where('role', 'owner')->where('is_active', true)->pluck('id'))->get();
        if ($subs->isEmpty()) {
            return;
        }
        [$title, $text] = self::words($notice);
        try {
            $push = new WebPush(['VAPID' => ['subject' => (string) config('app.url')] + self::keys()], ['TTL' => 86400, 'urgency' => 'high'], app()->bound('push.client') ? app('push.client') : null, logger: new NullLogger);
            foreach ($subs as $sub) {
                $push->queueNotification(new Subscription($sub->endpoint, $sub->key, $sub->auth, ContentEncoding::aes128gcm), json_encode(['title' => $title, 'text' => $text, 'url' => url('notices'), 'tag' => "notice-{$notice->id}"], JSON_UNESCAPED_UNICODE));
            }
            foreach ($push->flush() as $report) {
                $report->isSubscriptionExpired() && PushSub::where('hash', hash('sha256', $report->getEndpoint()))->delete();
            }
        } catch (Throwable $e) {
            Log::warning('A notice could not be sent to the phone: '.$e->getMessage());
        }
    }
}
