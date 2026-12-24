<?php

namespace App\Services;

use App\Models\Bill;
use App\Models\Member;
use App\Models\Notice;
use App\Support\Tenant;
use App\Support\Texts;

/** Tells the owner what somebody else did: voids, refunds, large discounts and cash that does not match. In the app, and on the phone when they allowed it. */
class Notices
{
    /** @param array<string, mixed> $data */
    public static function tell(string $kind, array $data): void
    {
        $me = Tenant::member();
        if ($me?->role === 'owner') {
            return;                                                 // they know what they did themselves
        }
        $notice = Notice::create(['branch_id' => Tenant::branch()->id, 'kind' => $kind, 'data' => $data, 'member_id' => $me?->id]);
        [$title, $text] = self::words($notice);
        Pushes::later(Member::where('role', 'owner')->where('is_active', true)->pluck('id'), $title, $text, 'notices', "notice-{$notice->id}");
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
}
