<?php

namespace App\Services;

use App\Exceptions\Refused;
use App\Models\Bill;
use App\Models\Customer;
use App\Models\GiftCard;
use App\Models\GiftMove;
use App\Models\Offer;
use App\Models\Pass;
use App\Models\PassItem;
use App\Models\PassMove;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\PointMove;
use App\Models\Service;
use App\Support\Audits;
use App\Support\Split;
use App\Support\Tenant;
use App\Support\Texts;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Packages, memberships, gift cards, points and offers. What is paid for the first three is a debt of the salon: a package becomes income
 * with each service, a gift card when somebody uses it, and a membership day by day while it runs.
 */
class Club
{
    /** Kind of thing => the account of the debt. */
    public const ACCOUNTS = ['pass' => 'passes', 'member' => 'memberships', 'gift' => 'gifts'];

    /** Letters and digits that nobody mixes up when a code is read aloud. */
    private const LETTERS = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    // ------------------------------------------------------------------ selling

    /**
     * The lines of a bill for what somebody buys now and uses later.
     *
     * @param  list<array<string, mixed>>  $wanted  plan_id, or gift with the amount
     * @return list<array<string, mixed>>
     */
    public function lines(array $wanted, ?Customer $customer): array
    {
        return array_map(function (array $one) use ($customer): array {
            if (isset($one['gift'])) {
                return ['kind' => 'gift', 'name' => 'গিফট কার্ড', 'price' => $one['gift'], 'sold' => $one];
            }
            $plan = Plan::where('is_active', true)->find($one['plan_id'] ?? 0) ?? throw new Refused('GONE', 'প্যাকেজটি আর নেই।', 'That package is no longer there.');
            $customer ?? throw new Refused('WHO', 'প্যাকেজ বা মেম্বারশিপ কার নামে হবে, কাস্টমার বাছুন।', 'Choose the customer who gets the package or membership.');

            return ['kind' => $plan->kind, 'name' => $plan->name, 'price' => $plan->price, 'sold' => ['plan' => $plan]];
        }, $wanted);
    }

    /** @param array<string, mixed> $sold */
    public function sold(Bill $bill, string $kind, int $price, array $sold): void
    {
        [$day, $by] = [$bill->day->copy(), Tenant::member()?->id];
        if ($kind === 'gift') {
            do {
                $code = implode('', array_map(fn (): string => self::LETTERS[random_int(0, strlen(self::LETTERS) - 1)], range(1, 10)));
            } while (GiftCard::where('code', $code)->exists());
            $months = (int) Tenant::salon()->setting('gift_months');
            $card = GiftCard::create(['branch_id' => $bill->branch_id, 'bill_id' => $bill->id, 'code' => $code, 'value' => $price, 'to_name' => $sold['to_name'] ?? null, 'message' => $sold['message'] ?? null, 'ends_on' => $months ? $day->addMonthsNoOverflow($months) : null]);
            GiftMove::create(['gift_card_id' => $card->id, 'bill_id' => $bill->id, 'kind' => 'sold', 'amount' => $price, 'day' => $bill->day, 'created_by' => $by]);

            return;
        }
        /** @var Plan $plan */
        $plan = $sold['plan'];
        // A membership bought before the old one is over starts when that one ends.
        $last = $kind === 'member' ? Pass::where(['customer_id' => $bill->customer_id, 'kind' => 'member', 'status' => 'live'])->max('ends_on') : null;
        $start = $last && Carbon::parse($last)->gte($day) ? Carbon::parse($last)->addDay() : $day;
        $pass = Pass::create(['branch_id' => $bill->branch_id, 'customer_id' => $bill->customer_id, 'plan_id' => $plan->id, 'bill_id' => $bill->id, 'kind' => $kind, 'name' => $plan->name, 'price' => $price, 'discount' => $plan->discount, 'products_too' => $plan->products_too,
            'starts_on' => $start, 'ends_on' => $plan->days ? $start->copy()->addDays($plan->days - 1) : null]);
        if ($kind === 'member') {
            PassMove::create(['pass_id' => $pass->id, 'bill_id' => $bill->id, 'kind' => 'sold', 'amount' => $price, 'day' => $bill->day, 'created_by' => $by]);

            return;
        }
        // The price is shared over the services by what they cost alone.
        $services = Service::with('prices')->findMany(array_column($plan->items, 'service_id'))->keyBy('id');
        $values = Split::by($price, array_map(fn (array $i): int => $i['qty'] * max(1, $services[$i['service_id']]?->priceRange()[0] ?? 1), $plan->items));
        foreach ($plan->items as $n => $one) {
            $item = PassItem::create(['pass_id' => $pass->id, 'service_id' => $one['service_id'], 'qty' => $one['qty'], 'value' => $values[$n]]);
            PassMove::create(['pass_id' => $pass->id, 'pass_item_id' => $item->id, 'bill_id' => $bill->id, 'kind' => 'sold', 'qty' => $one['qty'], 'amount' => $values[$n], 'day' => $bill->day, 'created_by' => $by]);
        }
    }

    // ------------------------------------------------------------------ using

    /** One service of a package that is paid already: what this one is worth. @param array<int, int> $taken how many of it this bill has already */
    public function cover(int $item, ?Customer $customer, int $service, Carbon $day, array &$taken): int
    {
        $item = PassItem::with('pass')->whereKey($item)->first();
        $pass = $item ? Pass::whereKey($item->pass_id)->lockForUpdate()->first() : null;
        if ($pass === null || $customer?->id !== $pass->customer_id || $item->service_id !== $service || ! $pass->isGood($day)) {
            throw new Refused('PASS', 'এই প্যাকেজ এই কাজে ব্যবহার করা যাবে না। মেয়াদ ও কাস্টমার দেখে নিন।', 'This package cannot be used here. Check its last day and the customer.', 409);
        }
        [$qty, $amount] = $this->rest($item->id);
        for ($n = 0; $n < ($taken[$item->id] ?? 0); $n++) {        // the ones before it on the same bill
            [$qty, $amount] = [$qty - 1, $amount - ($qty > 1 ? intdiv($amount, $qty) : $amount)];
        }
        if ($qty < 1) {
            throw new Refused('PASS_EMPTY', "\"{$pass->name}\" প্যাকেজের সবগুলো ব্যবহার হয়ে গেছে।", "Everything of \"{$pass->name}\" has been used.", 409);
        }
        $taken[$item->id] = ($taken[$item->id] ?? 0) + 1;

        return $qty > 1 ? intdiv($amount, $qty) : $amount;
    }

    public function used(Bill $bill, int $item, int $amount): void
    {
        PassMove::create(['pass_id' => PassItem::whereKey($item)->value('pass_id'), 'pass_item_id' => $item, 'bill_id' => $bill->id, 'kind' => 'use', 'qty' => -1, 'amount' => -$amount, 'day' => $bill->day, 'created_by' => Tenant::member()?->id]);
    }

    /** @return array{0: int, 1: int} how many are left and what they are worth */
    private function rest(int $item): array
    {
        $sum = PassMove::where('pass_item_id', $item)->selectRaw('sum(qty) as qty, sum(amount) as amount')->toBase()->first();

        return [(int) $sum->qty, (int) $sum->amount];
    }

    public static function card(string $code): GiftCard
    {
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code));

        return GiftCard::with('moves')->where('code', $code)->first() ?? throw new Refused('NO_CARD', 'এই কোডের গিফট কার্ড পাওয়া যায়নি।', 'There is no gift card with this code.', 404);
    }

    /** Pays a part of a bill with a gift card. */
    public function payWith(string $code, Bill $bill, int $amount): void
    {
        $card = self::card($code);
        GiftCard::whereKey($card->id)->lockForUpdate()->first();
        $card->load('moves');
        if ($card->status !== 'live' || ($card->ends_on !== null && $card->ends_on->lt($bill->day))) {
            throw new Refused('CARD_OVER', 'গিফট কার্ডটির মেয়াদ শেষ বা বাতিল হয়েছে।', 'The gift card has ended or was cancelled.', 409);
        }
        if ($card->left() < $amount) {
            throw new Refused('CARD_LEFT', 'গিফট কার্ডে এত টাকা নেই। আছে '.Texts::taka($card->left()).'।', 'There is not that much on the gift card.', 409, ['left' => $card->left()]);
        }
        GiftMove::create(['gift_card_id' => $card->id, 'bill_id' => $bill->id, 'kind' => 'use', 'amount' => -$amount, 'day' => $bill->day, 'created_by' => Tenant::member()?->id]);
    }

    // ------------------------------------------------------------------ discounts by a rule

    /**
     * A member's discount or one offer, whichever takes off more, and then points.
     *
     * @param  list<array<string, mixed>>  $lines  of the bill
     * @return list<array{kind: string, offer_id: ?int, name: string, amount: int, parts: array<int, int>}>
     */
    public function discounts(array $lines, ?Customer $customer, ?int $offer, int $points, Carbon $at, bool $member = true): array
    {
        $open = array_map(fn (array $l): int => in_array($l['kind'], ['service', 'product'], true) && ! ($l['pass_item_id'] ?? null) ? $l['gross'] : 0, $lines);
        $all = [];
        $pass = $customer && $member ? self::membership($customer, $at) : null;
        if ($pass) {
            $parts = array_map(fn (array $l, int $gross): int => $l['kind'] === 'service' || $pass->products_too ? Split::part($gross, $pass->discount) : 0, $lines, $open);
            $all[] = ['kind' => 'member', 'offer_id' => null, 'name' => $pass->name, 'parts' => $parts];
        }
        if ($offer !== null) {
            $rule = Offer::find($offer) ?? throw new Refused('GONE', 'অফারটি আর নেই।', 'That offer is no longer there.');
            $why = self::whyNot($rule, $customer, array_sum($open), $at);
            if ($why) {
                throw new Refused('OFFER', ...$why);
            }
            $fits = array_map(fn (array $l, int $gross): int => $rule->service_ids === null || in_array($l['service_id'], $rule->service_ids, true) ? $gross : 0, $lines, $open);
            $parts = $rule->percent ? array_map(fn (int $gross): int => Split::part($gross, $rule->percent), $fits) : Split::by(min((int) $rule->amount, array_sum($fits)), $fits);
            $all[] = ['kind' => 'offer', 'offer_id' => $rule->id, 'name' => $rule->name, 'parts' => $parts];
        }
        $all = array_map(fn (array $one): array => $one + ['amount' => array_sum($one['parts'])], $all);
        usort($all, fn (array $a, array $b): int => $b['amount'] <=> $a['amount']);
        $all = array_values(array_filter(array_slice($all, 0, 1), fn (array $one): bool => $one['amount'] > 0));
        if ($points > 0) {
            $rest = array_map(fn (int $gross, int $off): int => $gross - $off, $open, $all[0]['parts'] ?? array_fill(0, count($open), 0));
            if ($customer === null || ! Tenant::salon()->setting('points')['on'] || $points > $customer->points()) {
                throw new Refused('POINTS', 'কাস্টমারের এত পয়েন্ট নেই।', 'The customer does not have that many points.', 409);
            }
            if ($points * 100 > array_sum($rest)) {
                throw new Refused('DISCOUNT', 'পয়েন্ট বিলের চেয়ে বেশি।', 'The points are more than the bill.');
            }
            $all[] = ['kind' => 'points', 'offer_id' => null, 'name' => 'পয়েন্ট', 'amount' => $points * 100, 'parts' => Split::by($points * 100, $rest)];
        }

        return $all;
    }

    public static function membership(Customer $customer, Carbon $day): ?Pass
    {
        return Pass::where(['customer_id' => $customer->id, 'kind' => 'member', 'status' => 'live'])->whereDate('starts_on', '<=', $day)->whereDate('ends_on', '>=', $day)->orderByDesc('discount')->first();
    }

    /** Why an offer does not count for this bill, in both languages. @return array{0: string, 1: string}|null */
    public static function whyNot(Offer $offer, ?Customer $customer, int $total, Carbon $at): ?array
    {
        $day = $at->copy()->startOfDay();
        $minute = $at->hour * 60 + $at->minute;

        return match (true) {
            ! $offer->is_active || ($offer->from_day && $day->lt($offer->from_day)) || ($offer->to_day && $day->gt($offer->to_day)) => ['অফারটি আজ চালু নেই।', 'This offer does not run today.'],
            $offer->weekdays && ! in_array($at->dayOfWeek, $offer->weekdays, true) => ['অফারটি সপ্তাহের এই দিনে নেই।', 'This offer is not for this day of the week.'],
            ($offer->from_min !== null && $minute < $offer->from_min) || ($offer->to_min !== null && $minute >= $offer->to_min) => ['অফারটি এই সময়ে নেই।', 'This offer is not for this time of the day.'],
            $total < $offer->min_total => ['অফারের জন্য বিল আরও বড় হতে হবে।', 'The bill is too small for this offer.'],
            $offer->who === 'birthday' && ! $customer?->hasBirthday($day) => ['জন্মদিনের আগে-পরে ৭ দিনের মধ্যে এই অফার।', 'Only within 7 days of the birthday.'],
            $offer->who === 'new' && ($customer === null || $customer->bills()->where('status', 'issued')->exists()) => ['শুধু প্রথমবার আসা কাস্টমারের জন্য।', 'Only for a first visit.'],
            default => null,
        };
    }

    // ------------------------------------------------------------------ points

    /** After a bill: points for what was spent, and for whoever sent a new customer. */
    public function reward(Bill $bill, Customer $customer, int $spent, bool $first): void
    {
        $rule = Tenant::salon()->setting('points');
        if (! $rule['on']) {
            return;
        }
        $this->points($customer->id, 'earn', $rule['per'] > 0 ? intdiv($spent, $rule['per']) : 0, $bill->id);
        if ($first && $customer->referred_by && $spent > 0) {
            $this->points($customer->referred_by, 'refer', $rule['refer'], $bill->id, $customer->name);
            $this->points($customer->id, 'refer', $rule['referred'], $bill->id);
        }
    }

    public function points(int $customer, string $kind, int $points, ?int $bill = null, ?string $note = null): void
    {
        $points !== 0 && PointMove::create(['customer_id' => $customer, 'bill_id' => $bill, 'kind' => $kind, 'points' => $points, 'note' => $note ? Str::limit($note, 190) : null, 'created_by' => Tenant::member()?->id]);
    }

    /** Money given back takes back the points that came with it. */
    public function refund(Bill $bill, int $back): void
    {
        $spent = $bill->items->whereIn('kind', ['service', 'product'])->sum(fn ($i): int => $i->worth());
        $earned = (int) PointMove::where('bill_id', $bill->id)->where('kind', 'earn')->sum('points');
        $gone = -(int) PointMove::where('bill_id', $bill->id)->where('kind', 'refund')->sum('points');
        $bill->customer_id && $spent > 0 && $this->points($bill->customer_id, 'refund', -min($earned - $gone, intdiv($earned * $back + $spent - 1, $spent)), $bill->id);
    }

    // ------------------------------------------------------------------ turning around

    /** The bill is void: what it used comes back, and what it sold is cancelled, unless somebody used it already. */
    public function void(Bill $bill, string $day): void
    {
        $by = Tenant::member()?->id;
        foreach (Pass::with('moves')->where('bill_id', $bill->id)->lockForUpdate()->get() as $pass) {
            if ($pass->status !== 'live' || $pass->moves->whereNotIn('kind', ['sold', 'earn'])->sum('amount') !== 0) {
                throw new Refused('PASS_USED', "\"{$pass->name}\" থেকে সার্ভিস নেওয়া হয়ে গেছে। বিল বাতিল না করে কাস্টমারের পাতা থেকে বাকি টাকা ফেরত দিন।", "Services of \"{$pass->name}\" were used. Return the rest from the page of the customer instead.", 409);
            }
            $earned = -(int) $pass->moves->where('kind', 'earn')->sum('amount');
            $earned && Journal::post($bill->branch_id, $day, 'pass', $pass->id, ['club_income' => $earned, 'memberships' => -$earned]);
            foreach ($pass->moves->groupBy('pass_item_id') as $rows) {
                PassMove::create(['pass_id' => $pass->id, 'pass_item_id' => $rows->first()->pass_item_id, 'bill_id' => $bill->id, 'kind' => 'void', 'qty' => -$rows->sum('qty'), 'amount' => -$rows->sum('amount'), 'day' => $day, 'created_by' => $by]);
            }
            $pass->update(['status' => 'void']);
        }
        foreach (GiftCard::with('moves')->where('bill_id', $bill->id)->lockForUpdate()->get() as $card) {
            if ($card->status !== 'live' || $card->left() !== $card->value) {
                throw new Refused('CARD_USED', 'এই বিলের গিফট কার্ড ব্যবহার হয়ে গেছে, তাই বিল বাতিল করা যাবে না।', 'The gift card of this bill was used, so the bill cannot be voided.', 409);
            }
            GiftMove::create(['gift_card_id' => $card->id, 'bill_id' => $bill->id, 'kind' => 'void', 'amount' => -$card->value, 'day' => $day, 'created_by' => $by]);
            $card->update(['status' => 'void']);
        }
        foreach (PassMove::where('bill_id', $bill->id)->where('kind', 'use')->get() as $use) {
            PassMove::create(['pass_id' => $use->pass_id, 'pass_item_id' => $use->pass_item_id, 'bill_id' => $bill->id, 'kind' => 'void', 'qty' => -$use->qty, 'amount' => -$use->amount, 'day' => $day, 'created_by' => $by]);
            Pass::whereKey($use->pass_id)->where('status', 'ended')->update(['status' => 'live']);
        }
        foreach (GiftMove::where('bill_id', $bill->id)->where('kind', 'use')->get() as $use) {
            GiftMove::create(['gift_card_id' => $use->gift_card_id, 'bill_id' => $bill->id, 'kind' => 'void', 'amount' => -$use->amount, 'day' => $day, 'created_by' => $by]);
            GiftCard::whereKey($use->gift_card_id)->where('status', 'ended')->update(['status' => 'live']);
        }
        foreach (PointMove::where('bill_id', $bill->id)->groupBy('customer_id')->selectRaw('customer_id, sum(points) as points')->pluck('points', 'customer_id') as $customer => $points) {
            $this->points($customer, 'void', -(int) $points, $bill->id);
        }
    }

    /** Ends a package or membership early. The owner decides what is given back; the rest of what is left was earned by keeping it open. */
    public function giveBack(Pass $pass, string $uuid, string $method, int $amount, string $reason): void
    {
        DB::transaction(function () use ($pass, $uuid, $method, $amount, $reason): void {
            if (Payment::where('uuid', $uuid)->exists()) {
                return;
            }
            $this->earn($pass->branch_id, today());
            $pass = Pass::with('moves', 'bill.payments', 'bill.refunds')->whereKey($pass->id)->lockForUpdate()->firstOrFail();
            if ($pass->status !== 'live') {
                throw new Refused('ENDED', 'এটি আগেই শেষ হয়েছে।', 'It has already ended.', 409);
            }
            if ($pass->bill->due() > 0) {
                throw new Refused('DUE', 'এর বিলে বকেয়া আছে। আগে বকেয়া মেটান, অথবা ব্যবহার না হলে বিল বাতিল করুন।', 'Its bill has money due. Settle that first, or void the bill if nothing was used.', 409);
            }
            if ($amount > $pass->left()) {
                throw new Refused('TOO_MUCH', 'বাকি মূল্যের চেয়ে বেশি ফেরত দেওয়া যায় না।', 'That is more than what is left of it.');
            }
            [$day, $left, $by] = [today()->format('Y-m-d'), $pass->left(), Tenant::member()?->id];
            foreach ($pass->moves->groupBy('pass_item_id') as $rows) {
                ($rows->sum('amount') || $rows->sum('qty')) && PassMove::create(['pass_id' => $pass->id, 'pass_item_id' => $rows->first()->pass_item_id, 'kind' => 'return', 'qty' => -$rows->sum('qty'), 'amount' => -$rows->sum('amount'), 'day' => $day, 'created_by' => $by]);
            }
            $amount > 0 && Payment::create(['uuid' => $uuid, 'branch_id' => Tenant::branch()->id, 'customer_id' => $pass->customer_id, 'kind' => 'refund', 'method' => $method, 'amount' => -$amount, 'day' => $day, 'note' => Str::limit($reason, 190), 'created_by' => $by]);
            Journal::post(Tenant::branch()->id, $day, 'pass', $pass->id, [self::ACCOUNTS[$pass->kind] => $left, $method => -$amount, 'club_income' => $amount - $left]);
            $pass->update(['status' => 'returned']);
            Audits::note('pass.return', $pass->customer->name, ['name' => $pass->name, 'amount' => $amount, 'reason' => $reason]);
        }, 4);
    }

    /**
     * Every night: a membership has earned another day, and what ran out is no longer owed. It can be run as often as one likes and
     * catches up with the days that were missed.
     */
    public function earn(?int $branch = null, ?Carbon $day = null): void
    {
        $day ??= today();
        Pass::with('moves')->where('status', 'live')->whereNotNull('ends_on')->when($branch, fn ($q) => $q->where('branch_id', $branch))->where(fn ($q) => $q->where('kind', 'member')->orWhereDate('ends_on', '<', $day))
            ->chunkById(200, function (Collection $passes) use ($day): void {
                foreach ($passes as $one) {
                    DB::transaction(function () use ($one, $day): void {
                        $pass = Pass::with('moves')->whereKey($one->id)->lockForUpdate()->first();
                        $over = $pass->ends_on->lt($day);
                        if ($pass->status !== 'live') {
                            return;
                        }
                        if ($pass->kind === 'member') {
                            $all = (int) $pass->starts_on->diffInDays($pass->ends_on) + 1;
                            $gone = max(0, min($all, (int) $pass->starts_on->diffInDays($day, false)));        // whole days that are over
                            $earned = intdiv($pass->price * $gone, $all) + (int) $pass->moves->where('kind', 'earn')->sum('amount');
                            $this->move($pass, null, 'earn', 0, $earned, $day);
                        } elseif ($over) {
                            foreach ($pass->moves->groupBy('pass_item_id') as $rows) {
                                $this->move($pass, $rows->first()->pass_item_id, 'end', (int) $rows->sum('qty'), (int) $rows->sum('amount'), $day);
                            }
                        }
                        $over && $pass->update(['status' => 'ended']);
                    }, 4);
                }
            });
        GiftCard::where('status', 'live')->whereDate('ends_on', '<', $day)->when($branch, fn ($q) => $q->where('branch_id', $branch))->chunkById(200, function (Collection $cards) use ($day): void {
            foreach ($cards as $one) {
                DB::transaction(function () use ($one, $day): void {
                    $card = GiftCard::with('moves')->whereKey($one->id)->lockForUpdate()->first();
                    $left = $card->left();
                    if ($card->status === 'live') {
                        $left > 0 && GiftMove::create(['gift_card_id' => $card->id, 'kind' => 'end', 'amount' => -$left, 'day' => $day]);
                        $left > 0 && Journal::post($card->branch_id, $day->format('Y-m-d'), 'gift', $card->id, ['gifts' => $left, 'club_income' => -$left]);
                        $card->update(['status' => 'ended']);
                    }
                }, 4);
            }
        });
    }

    private function move(Pass $pass, ?int $item, string $kind, int $qty, int $amount, Carbon $day): void
    {
        if ($amount === 0 && $qty === 0) {
            return;
        }
        PassMove::create(['pass_id' => $pass->id, 'pass_item_id' => $item, 'kind' => $kind, 'qty' => -$qty, 'amount' => -$amount, 'day' => $day]);
        Journal::post($pass->branch_id, $day->format('Y-m-d'), 'pass', $pass->id, [self::ACCOUNTS[$pass->kind] => $amount, 'club_income' => -$amount]);
    }
}
