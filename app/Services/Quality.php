<?php

namespace App\Services;

use App\Exceptions\Refused;
use App\Models\Bill;
use App\Models\BillItem;
use App\Models\Member;
use App\Models\Rating;
use App\Models\Redo;
use App\Support\Audits;
use App\Support\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** How good the work was: what customers say, what had to be done again, and who comes back. */
class Quality
{
    /** An answer to a bill older than this says little about the work. */
    public const OPEN_DAYS = 30;

    /** The link for this bill. One bill has one answer. */
    public static function ask(Bill $bill): Rating
    {
        return Rating::firstOrCreate(['bill_id' => $bill->id], ['code' => Str::lower(Str::random(20))]);
    }

    /** @param array<int|string, int> $stars line of the bill => 1 to 5 */
    public function rate(Rating $rating, array $stars, ?string $comment, string $source): void
    {
        DB::transaction(function () use ($rating, $stars, $comment, $source): void {
            $rating = Rating::with('bill.items')->whereKey($rating->id)->lockForUpdate()->firstOrFail();
            if ($rating->rated_at !== null) {
                throw new Refused('RATED', 'এই বিলের মতামত আগেই দেওয়া হয়েছে।', 'This bill was already rated.', 409);
            }
            if (! self::open($rating->bill)) {
                throw new Refused('TOO_OLD', 'মতামত দেওয়ার সময় শেষ।', 'It is too late to rate this.', 410);
            }
            $lines = $rating->bill->items->where('kind', 'service')->modelKeys();
            $stars = array_intersect_key($stars, array_flip($lines));
            if ($stars === []) {
                throw new Refused('NOTHING', 'অন্তত একটি কাজের জন্য তারা দিন।', 'Give stars to at least one service.');
            }
            foreach ($stars as $item => $n) {
                $rating->items()->create(['bill_item_id' => $item, 'stars' => $n]);
            }
            $rating->update(['comment' => $comment, 'source' => $source, 'rated_at' => now()]);
        }, 3);
    }

    public static function open(Bill $bill): bool
    {
        return $bill->status === 'issued' && $bill->day->gte(today()->subDays(self::OPEN_DAYS));
    }

    /** @param array{uuid: string, member_id: int, day: string, reason: string, move: bool} $in */
    public function redo(BillItem $item, array $in): Redo
    {
        return DB::transaction(function () use ($item, $in): Redo {
            if ($same = Redo::where('uuid', $in['uuid'])->first()) {
                return $same;
            }
            Bill::whereKey($item->bill_id)->lockForUpdate()->first();
            if ($item->kind !== 'service' || $item->bill->status !== 'issued') {
                throw new Refused('NOT_REDO', 'শুধু চালু বিলের সার্ভিস আবার করা যায়।', 'Only a service of a standing bill can be done again.');
            }
            $moved = $in['move'] && app(Commission::class)->move($item, $in['member_id'], today()->format('Y-m-d'));
            $redo = Redo::create(['uuid' => $in['uuid'], 'bill_item_id' => $item->id, 'member_id' => $in['member_id'], 'day' => $in['day'], 'reason' => $in['reason'], 'moved' => $moved, 'created_by' => Tenant::member()?->id]);
            Audits::note('work.redo', $item->name, ['bill' => $item->bill->number, 'by' => $redo->member->name, 'reason' => $in['reason'], 'moved' => $moved]);

            return $redo;
        }, 3);
    }

    /** Everybody who served customers in a period. @return array<string, mixed> */
    public function report(Carbon $from, Carbon $to): array
    {
        $salon = Tenant::id();
        // Every service of the period and later, so it can be seen who came again.
        $work = DB::table('bill_item_member as s')->join('bill_items as i', 'i.id', '=', 's.bill_item_id')->join('bills as b', 'b.id', '=', 'i.bill_id')
            ->where('b.salon_id', $salon)->where('b.status', 'issued')->where('i.kind', 'service')->whereDate('b.day', '>=', $from)
            ->get(['s.member_id', 'i.id as item', 'b.customer_id', 'b.day'])->map(fn ($r) => (object) ['member' => (int) $r->member_id, 'item' => (int) $r->item, 'customer' => $r->customer_id, 'day' => substr($r->day, 0, 10)]);
        $stars = DB::table('rating_items')->where('salon_id', $salon)->pluck('stars', 'bill_item_id');
        $again = Redo::whereDate('day', '>=', $from)->get()->groupBy('bill_item_id');
        $visits = $work->whereNotNull('customer')->groupBy('customer');
        $last = $to->format('Y-m-d');
        $people = $work->where('day', '<=', $last)->groupBy('member')->map(function ($own, int $member) use ($stars, $again, $visits): array {
            $rated = $own->map(fn ($w) => $stars[$w->item] ?? null)->filter();
            [$back, $same] = [0, 0];
            $first = $own->whereNotNull('customer')->groupBy('customer')->map(fn ($all) => $all->min('day'));
            foreach ($first as $customer => $day) {
                $later = $visits[$customer]->where('day', '>', $day);
                $back += $later->isNotEmpty() ? 1 : 0;
                $same += $later->contains('member', $member) ? 1 : 0;
            }

            return ['member_id' => $member, 'works' => $own->count(), 'rated' => $rated->count(), 'stars' => $rated->isEmpty() ? null : round($rated->avg(), 1), 'low' => $rated->filter(fn ($n) => $n <= 2)->count(), 'redo' => $own->filter(fn ($w) => isset($again[$w->item]))->count(),
                'customers' => $first->count(), 'back' => $back, 'same' => $same];
        });
        $names = Member::pluck('name', 'id');

        return [
            'people' => $people->map(fn (array $p): array => ['name' => $names[$p['member_id']] ?? ''] + $p)->sortByDesc('works')->values(),
            'comments' => Rating::with('items.item.shares.member', 'bill.customer')->whereNotNull('rated_at')->whereDate('rated_at', '>=', $from)->whereDate('rated_at', '<=', $to)->orderByDesc('rated_at')->limit(100)->get()->map(fn (Rating $r): array => [
                'bill_id' => $r->bill_id, 'number' => $r->bill->number, 'customer' => $r->bill->customer?->name, 'comment' => $r->comment, 'source' => $r->source, 'at' => $r->rated_at->format('Y-m-d\TH:i'),
                'items' => $r->items->map(fn ($i): array => ['name' => $i->item->name, 'stars' => $i->stars, 'staff' => $i->item->shares->pluck('member.name')->all()])->all()]),
            'redos' => Redo::with('item.shares.member', 'item.bill', 'member')->whereDate('day', '>=', $from)->whereDate('day', '<=', $to)->orderByDesc('day')->orderByDesc('id')->limit(100)->get()->map(fn (Redo $r): array => ['id' => $r->id, 'bill_id' => $r->item->bill_id, 'number' => $r->item->bill->number, 'name' => $r->item->name,
                'staff' => $r->item->shares->pluck('member.name')->all(), 'by' => $r->member->name, 'day' => $r->day->format('Y-m-d'), 'reason' => $r->reason, 'moved' => $r->moved]),
        ];
    }
}
