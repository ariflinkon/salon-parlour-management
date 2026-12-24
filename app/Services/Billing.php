<?php

namespace App\Services;

use App\Exceptions\Refused;
use App\Models\AdvanceMove;
use App\Models\Bill;
use App\Models\BillItem;
use App\Models\Booking;
use App\Models\BookingItem;
use App\Models\Branch;
use App\Models\BridalFile;
use App\Models\Customer;
use App\Models\Deposit;
use App\Models\LedgerLine;
use App\Models\Member;
use App\Models\Payment;
use App\Models\PointMove;
use App\Models\Product;
use App\Models\Refund;
use App\Models\Service;
use App\Models\Token;
use App\Support\Audits;
use App\Support\Counter;
use App\Support\Split;
use App\Support\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Bills, payments, advances, refunds and voids. The server works out every amount again; what the app shows is only a preview. */
class Billing
{
    /**
     * @param  array<string, mixed>  $in  uuid, customer_id, booking_id, items, discount, discount_reason, tips, payments, issued_at, offline, travel, sell, offer_id, points; and only from inside: extra, a list of lines that are neither service nor product
     */
    public function issue(Branch $branch, array $in): Bill
    {
        return DB::transaction(function () use ($branch, $in): Bill {
            if ($same = Bill::where('uuid', $in['uuid'])->first()) {
                return $same;
            }
            $maker = Tenant::member();
            $customer = isset($in['customer_id']) ? Customer::whereKey($in['customer_id'])->lockForUpdate()->firstOrFail() : null;
            $booking = isset($in['booking_id']) ? Booking::whereKey($in['booking_id'])->lockForUpdate()->firstOrFail() : null;
            if ($booking?->bills()->where('status', 'issued')->exists()) {
                throw new Refused('BILLED', 'এই বুকিংয়ের বিল আগেই হয়েছে।', 'This booking already has a bill.', 409);
            }
            // What was agreed with a bride is what she is billed, whatever the app sent.
            $event = $booking?->event()->first();
            $event && $in = app(Bridal::class)->agreed($event, $in);
            $customer = $event ? Customer::whereKey($in['customer_id'])->lockForUpdate()->firstOrFail() : $customer;
            $visit = $event ? null : $booking?->visit;
            $extra = $in['extra'] ?? ($visit?->charge ? [['kind' => 'travel', 'name' => 'যাতায়াত', 'price' => (int) ($in['travel'] ?? $visit->charge), 'list' => $visit->charge]] : []);
            $club = app(Club::class);
            $extra = [...$extra, ...$club->lines($in['sell'] ?? [], $customer)];
            $at = isset($in['issued_at']) ? Carbon::parse($in['issued_at'])->setTimezone(config('app.timezone')) : now();
            // The clock of a phone may be wrong. A bill made offline is at most a week old and never from the future.
            $at = $at->isFuture() || $at->lt(now()->subWeek()) ? now() : $at;
            $day = $at->format('Y-m-d');
            $agreed = $in['agreed'] ?? 0;                           // so many of the first lines have a price that is settled
            [$lines, $list, $given] = $this->lines($in['items'], $extra, $agreed, $customer, $at);
            $subtotal = array_sum(array_column($lines, 'gross'));
            $discount = (int) ($in['discount'] ?? 0);
            // The way to a customer and a fee are never discounted; in a bridal file only what was agreed is.
            $weights = array_map(fn (array $line, int $n): int => in_array($line['kind'], ['service', 'product'], true) && ! ($line['pass_item_id'] ?? null) && ($agreed === 0 || $n < $agreed) ? $line['gross'] : 0, $lines, array_keys($lines));
            // Without internet the counter may not have known of a membership and taken the full price; then it stays at that.
            // First what a rule takes off, a membership, an offer or points; nobody needs a permission for that.
            $rules = $event ? [] : $club->discounts($lines, $customer, $in['offer_id'] ?? null, (int) ($in['points'] ?? 0), $at, ! ($in['offline'] ?? false) || ($in['member'] ?? false));
            foreach ($rules as $rule) {
                foreach ($rule['parts'] as $n => $part) {
                    $lines[$n]['discount'] += $part;
                    $weights[$n] -= $part;
                }
            }
            if ($discount > array_sum($weights)) {
                throw new Refused('DISCOUNT', 'ছাড় বিলের চেয়ে বেশি।', 'The discount is more than the bill.');
            }
            // Selling below the list counts as a discount too, or the limit would mean nothing.
            $this->checkLimit($maker, $list, $given + ($agreed ? 0 : $discount));
            foreach (Split::by($discount, $weights) as $n => $part) {
                $lines[$n]['discount'] += $part;
            }
            $byHand = $discount;
            $discount += array_sum(array_column($rules, 'amount'));
            // Of a price that was settled before, the VAT is a part. Otherwise the salon chooses whether it comes on top.
            [$lines, $vat, $added] = $this->vat($lines, $event !== null || isset($in['extra']));
            $total = $subtotal - $discount + $added;
            $tips = array_values(array_filter($in['tips'] ?? [], fn (array $tip): bool => $tip['amount'] > 0));
            $tip = array_sum(array_column($tips, 'amount'));
            $payments = array_values(array_filter($in['payments'] ?? [], fn (array $p): bool => $p['amount'] > 0));
            $covered = array_sum(array_map(fn (array $l): int => ($l['pass_item_id'] ?? null) ? $l['gross'] : 0, $lines));
            $covered > 0 && $payments[] = ['method' => 'pass', 'amount' => $covered];
            $paid = array_sum(array_column($payments, 'amount'));
            $money = array_sum(array_column(array_filter($payments, fn (array $p): bool => ! isset(Journal::STORED[$p['method']])), 'amount'));
            if ($paid > $total + $tip) {
                throw new Refused('TOO_MUCH', 'পেমেন্ট বিলের চেয়ে বেশি হয়েছে।', 'The payments are more than the bill.');
            }
            if ($tip > $money) {
                throw new Refused('TIP_UNPAID', 'টিপসের টাকা পেমেন্টে নেই।', 'The tips are not in the payments.');
            }
            if ($paid < $total + $tip && $customer === null) {
                throw new Refused('WHO_OWES', 'বকেয়া রাখতে হলে কাস্টমারের নাম লাগবে।', 'A bill with money due needs a customer.');
            }

            $first = $customer && ! $customer->bills()->where('status', 'issued')->exists();
            $seats = $booking ? $booking->items()->whereNotNull('place_id')->orderBy('starts_at')->get()->all() : [];
            $bill = Bill::create([
                'uuid' => $in['uuid'], 'branch_id' => $branch->id, 'number' => Counter::next('bill'), 'customer_id' => $customer?->id, 'booking_id' => $booking?->id, 'bridal_file_id' => $in['bridal_file_id'] ?? null, 'day' => $day, 'issued_at' => $at,
                'list_total' => $list, 'subtotal' => $subtotal, 'discount' => $discount, 'discount_reason' => $in['discount_reason'] ?? null, 'tips' => $tip, 'vat' => $vat, 'total' => $total, 'was_offline' => (bool) ($in['offline'] ?? false), 'created_by' => $maker->id,
            ]);
            $work = [];
            foreach ($lines as $line) {
                $seat = $line['service_id'] ? array_find_key($seats, fn (BookingItem $one): bool => $one->service_id === $line['service_id']) : null;
                $item = $bill->items()->create(['pass_item_id' => $line['pass_item_id'] ?? null, 'place_id' => $seat === null ? null : $seats[$seat]->place_id, 'vat' => $line['vat'], 'added' => $line['added'], 'kind' => $line['kind'], 'service_id' => $line['service_id'], 'product_id' => $line['product_id'], 'name' => $line['name'], 'qty' => $line['qty'],
                    'list_price' => $line['list_price'], 'unit_price' => $line['unit_price'], 'discount' => $line['discount'], 'total' => $line['gross'] - $line['discount']]);
                if ($seat !== null) {
                    unset($seats[$seat]);
                }
                ($line['pass_item_id'] ?? null) && $club->used($bill, $line['pass_item_id'], $line['gross']);
                isset($line['sold']) && $club->sold($bill, $line['kind'], $line['gross'], $line['sold']);
                foreach ($line['staff'] as $one) {
                    $item->shares()->create($one);
                }
                $line['product_id'] && app(Stock::class)->take($line['product'], $branch->id, 1000 * $line['product']->pack * $line['qty'], 'sale', 'bill', $bill->id, $day);
                $line['service_id'] && $work[] = [$item, $line['length'], $line['staff'][0]['member_id'] ?? null];
            }
            foreach ($rules as $rule) {
                $bill->offers()->create(['kind' => $rule['kind'], 'offer_id' => $rule['offer_id'], 'name' => $rule['name'], 'amount' => $rule['amount']]);
                $rule['kind'] === 'points' && $club->points($customer->id, 'use', -intdiv($rule['amount'], 100), $bill->id);
            }
            foreach ($tips as $one) {
                $bill->tipLines()->create(['member_id' => Member::findOrFail($one['member_id'])->id, 'amount' => $one['amount']]);
            }
            $gross = collect($lines)->groupBy('kind')->map(fn ($of) => $of->sum('gross'));
            Journal::post($branch->id, $day, 'bill', $bill->id, [
                'receivable' => $total + $tip, 'discounts' => $discount, 'service_income' => -($gross['service'] ?? 0), 'product_income' => -($gross['product'] ?? 0),
                'other_income' => -($gross['travel'] ?? 0) - ($gross['fee'] ?? 0) - ($gross['rental'] ?? 0), 'tips_payable' => -$tip,
                'passes' => -($gross['pass'] ?? 0), 'memberships' => -($gross['member'] ?? 0), 'gifts' => -($gross['gift'] ?? 0), 'vat_payable' => -$vat, 'vat_inside' => $vat - $added,
            ]);
            $this->receive($bill, $payments, $tip, $day);
            app(Commission::class)->issue($bill);
            app(Materials::class)->forBill($bill, $work, $booking);
            $customer && $club->reward($bill, $customer, array_sum(array_map(fn (array $l): int => in_array($l['kind'], ['service', 'product'], true) ? $l['gross'] - $l['discount'] : 0, $lines)), $first);

            if ($booking) {
                $booking->status !== 'done' && in_array($booking->status, ['confirmed', 'serving'], true) && app(Bookings::class)->to($booking, 'done');
                Token::where('booking_id', $booking->id)->where('status', 'serving')->update(['status' => 'done']);
            }
            // Without internet a walk-in is billed straight from the queue, with no booking in between.
            isset($in['token_uuid']) && Token::where('uuid', $in['token_uuid'])->where('status', 'waiting')->update(['status' => 'done']);
            $event && app(Bridal::class)->settle($event->bridal_file_id);
            $event || Notices::discount($bill, $given + $byHand);
            $byHand > 0 && ! $event && Audits::note('bill.discount', "#{$bill->number}", ['discount' => $byHand, 'subtotal' => $subtotal, 'reason' => $in['discount_reason'] ?? null]);

            return $bill;
        }, 4);
    }

    /** Money that comes later for a bill that was not fully paid. */
    public function payDue(Bill $bill, string $uuid, string $method, int $amount, ?string $trx, ?string $code = null): Payment
    {
        return DB::transaction(function () use ($bill, $uuid, $method, $amount, $trx, $code): Payment {
            if ($same = Payment::where('uuid', $uuid)->first()) {
                return $same;
            }
            $bill = Bill::with('payments', 'refunds')->whereKey($bill->id)->lockForUpdate()->firstOrFail();
            if ($amount > $bill->due()) {
                throw new Refused('TOO_MUCH', 'বকেয়ার চেয়ে বেশি টাকা নেওয়া যায় না।', 'That is more than what is due.');
            }

            return $this->pay($bill, ['uuid' => $uuid, 'method' => $method, 'amount' => $amount, 'trx' => $trx, 'code' => $code], 'due', today()->format('Y-m-d'));
        }, 4);
    }

    /** Money before the service. It is a debt of the salon until a bill uses it. */
    public function advance(Customer $customer, ?Booking $booking, string $uuid, string $method, int $amount, ?string $trx, ?string $note = null, ?BridalFile $file = null): Payment
    {
        return DB::transaction(function () use ($customer, $booking, $uuid, $method, $amount, $trx, $note, $file): Payment {
            if ($same = Payment::where('uuid', $uuid)->first()) {
                return $same;
            }
            $this->freshTrx($method, $trx);
            $day = today()->format('Y-m-d');
            $payment = Payment::create(['uuid' => $uuid, 'branch_id' => Tenant::branch()->id, 'customer_id' => $customer->id, 'booking_id' => $booking?->id, 'bridal_file_id' => $file?->id, 'kind' => 'advance', 'method' => $method,
                'amount' => $amount, 'trx' => $trx, 'day' => $day, 'note' => $note, 'created_by' => Tenant::member()?->id]);
            AdvanceMove::create(['customer_id' => $customer->id, 'booking_id' => $booking?->id, 'bridal_file_id' => $file?->id, 'amount' => $amount]);
            Journal::post($payment->branch_id, $day, 'payment', $payment->id, [$method => $amount, 'advances' => -$amount]);

            return $payment;
        }, 4);
    }

    /** Money for a bridal file. What is due on its bills is paid first, the rest is an advance for the events to come. */
    public function payFile(BridalFile $file, string $uuid, string $method, int $amount, ?string $trx): void
    {
        DB::transaction(function () use ($file, $uuid, $method, $amount, $trx): void {
            if (Payment::where('uuid', $uuid)->exists()) {
                return;
            }
            $file = BridalFile::whereKey($file->id)->lockForUpdate()->firstOrFail();
            if ($amount > Bridal::money($file)['remaining']) {
                throw new Refused('TOO_MUCH', 'বাকি টাকার চেয়ে বেশি নেওয়া যায় না।', 'That is more than what remains.');
            }
            $this->freshTrx($method, $trx);
            foreach (Bill::with('payments', 'refunds')->where('bridal_file_id', $file->id)->where('status', 'issued')->orderBy('id')->lockForUpdate()->get() as $bill) {
                $part = min($amount, $bill->due());
                if ($part > 0) {
                    $this->pay($bill, ['uuid' => $uuid, 'method' => $method, 'amount' => $part, 'trx' => $trx], 'due', today()->format('Y-m-d'), false);
                    [$amount, $uuid] = [$amount - $part, (string) Str::uuid()];
                }
            }
            $amount > 0 && $this->advance($file->customer, null, $uuid, $method, $amount, $trx, null, $file);
        }, 4);
    }

    /** Gives an advance back, for example after a cancelled booking. */
    public function returnAdvance(Customer $customer, string $uuid, string $method, int $amount, string $reason, ?BridalFile $file = null): Payment
    {
        return DB::transaction(function () use ($customer, $uuid, $method, $amount, $reason, $file): Payment {
            if ($same = Payment::where('uuid', $uuid)->first()) {
                return $same;
            }
            Customer::whereKey($customer->id)->lockForUpdate()->first();
            if ($amount > $customer->advance($file?->id)) {
                throw new Refused('TOO_MUCH', 'কাস্টমারের এত অগ্রিম জমা নেই।', 'The customer does not have that much in advance.');
            }
            // The points that came with a top-up go back with it.
            $bonus = $file ? 0 : (int) PointMove::where('customer_id', $customer->id)->where('kind', 'bonus')->sum('points');
            $bonus > 0 && app(Club::class)->points($customer->id, 'bonus', -intdiv($bonus * $amount, $customer->advance()));
            $day = today()->format('Y-m-d');
            $payment = Payment::create(['uuid' => $uuid, 'branch_id' => Tenant::branch()->id, 'customer_id' => $customer->id, 'bridal_file_id' => $file?->id, 'kind' => 'refund', 'method' => $method, 'amount' => -$amount, 'day' => $day,
                'note' => Str::limit($reason, 190), 'created_by' => Tenant::member()?->id]);
            AdvanceMove::create(['customer_id' => $customer->id, 'bridal_file_id' => $file?->id, 'amount' => -$amount]);
            Journal::post($payment->branch_id, $day, 'payment', $payment->id, ['advances' => $amount, $method => -$amount]);
            Audits::note('advance.return', $customer->name, ['amount' => $amount, 'reason' => $reason]);

            return $payment;
        }, 4);
    }

    /** Reception looked the TrxID up in the wallet of the salon: it is there, or it is not. */
    public function checkDeposit(Deposit $deposit, bool $accept, ?int $amount): Deposit
    {
        return DB::transaction(function () use ($deposit, $accept, $amount): Deposit {
            $deposit = Deposit::with('booking.customer')->whereKey($deposit->id)->lockForUpdate()->firstOrFail();
            if ($deposit->status !== 'waiting') {
                return $deposit;
            }
            // The amount that really came counts, not the one that was typed.
            $deposit->update(['status' => $accept ? 'accepted' : 'refused', 'amount' => $amount ?? $deposit->amount, 'checked_by' => Tenant::member()?->id, 'checked_at' => now()]);
            $accept && $this->advance($deposit->booking->customer, $deposit->booking, (string) Str::uuid(), $deposit->method, $deposit->amount, $deposit->trx);
            Audits::note($accept ? 'deposit.accept' : 'deposit.refuse', $deposit->trx, ['amount' => $deposit->amount]);

            return $deposit;
        }, 4);
    }

    /**
     * Takes back a service or a product. What is still due goes down first, the rest is money back.
     *
     * @param  list<array{bill_item_id: int, qty?: int, amount: int, restock?: bool}>  $lines
     */
    public function refund(Bill $bill, string $uuid, array $lines, string $method, string $reason): Bill
    {
        return DB::transaction(function () use ($bill, $uuid, $lines, $method, $reason): Bill {
            $bill = Bill::with('items', 'payments', 'refunds', 'customer')->whereKey($bill->id)->lockForUpdate()->firstOrFail();
            if ($bill->refunds->contains('uuid', $uuid)) {
                return $bill;
            }
            $this->mustStand($bill);
            [$day, $all, $due, $vat, $added] = [today()->format('Y-m-d'), 0, $bill->due(), 0, 0];
            foreach ($lines as $line) {
                $item = $bill->items->find($line['bill_item_id']) ?? throw new Refused('GONE', 'বিলের লাইনটি পাওয়া যায়নি।', 'That line of the bill was not found.');
                if (in_array($item->kind, BillItem::PREPAID, true) || $item->pass_item_id) {
                    throw new Refused('PREPAID', 'প্যাকেজ, মেম্বারশিপ বা গিফট কার্ডের টাকা এভাবে ফেরত হয় না। কাস্টমারের পাতা থেকে করুন, অথবা বিল বাতিল করুন।', 'Packages, memberships and gift cards are not returned this way. Use the page of the customer, or void the bill.');
                }
                $before = $bill->refunds->where('bill_item_id', $item->id);
                $qty = $item->kind === 'product' ? (int) ($line['qty'] ?? 0) : 0;
                if ($line['amount'] > $item->worth() - $before->sum('amount') || $qty > $item->qty - $before->sum('qty')) {
                    throw new Refused('TOO_MUCH', "\"{$item->name}\"-এর জন্য এত ফেরত দেওয়া যায় না।", "That is more than what can be given back for \"{$item->name}\".");
                }
                $restock = $qty > 0 && ($line['restock'] ?? false);
                Refund::create(['uuid' => $uuid, 'bill_id' => $bill->id, 'bill_item_id' => $item->id, 'qty' => $qty, 'amount' => $line['amount'], 'restocked' => $restock, 'reason' => $reason, 'day' => $day, 'created_by' => Tenant::member()->id]);
                $restock && $this->putBack($bill, $item, $qty, 'return', $day);
                app(Commission::class)->refund($bill, $item, $item->worth() - (int) $before->sum('amount'), $line['amount'], $day);
                $part = fn (int $of): int => $item->worth() > 0 ? intdiv($of * ($before->sum('amount') + $line['amount']), $item->worth()) - intdiv($of * $before->sum('amount'), $item->worth()) : 0;
                [$vat, $added] = [$vat + $part($item->vat), $added + $part($item->added)];
                $all += $line['amount'];
            }
            if ($all <= 0) {
                throw new Refused('NOTHING', 'ফেরতের পরিমাণ লিখুন।', 'Enter an amount to give back.');
            }
            Journal::post($bill->branch_id, $day, 'bill', $bill->id, ['refunds' => $all - $added, 'receivable' => -$all, 'vat_payable' => $vat, 'vat_inside' => $added - $vat]);
            app(Club::class)->refund($bill, $all);
            $back = $all - min($all, $due);
            if ($back > 0) {
                $this->pay($bill, ['method' => $method, 'amount' => -$back, 'note' => $reason], 'refund', $day);
            }
            Audits::note('bill.refund', "#{$bill->number}", ['amount' => $all, 'reason' => $reason]);
            Tenant::salon()->setting('alerts')['refund'] && Notices::tell('refund', ['bill_id' => $bill->id, 'number' => $bill->number, 'amount' => $all, 'reason' => $reason]);

            return $bill->refresh()->load('items', 'payments', 'refunds');
        }, 4);
    }

    /** The bill stays, marked void, and everything it did is turned around today. */
    public function void(Bill $bill, string $reason): Bill
    {
        return DB::transaction(function () use ($bill, $reason): Bill {
            $bill = Bill::with('items', 'payments', 'refunds')->whereKey($bill->id)->lockForUpdate()->firstOrFail();
            if ($bill->status === 'void') {
                return $bill;
            }
            $day = today()->format('Y-m-d');
            app(Club::class)->void($bill, $day);
            foreach ($bill->payments->groupBy('method') as $method => $rows) {
                $sum = (int) $rows->sum('amount');
                if ($sum !== 0) {
                    Payment::create(['uuid' => (string) Str::uuid(), 'branch_id' => $bill->branch_id, 'customer_id' => $bill->customer_id, 'bill_id' => $bill->id, 'bridal_file_id' => $bill->bridal_file_id, 'kind' => 'void', 'method' => $method, 'amount' => -$sum,
                        'day' => $day, 'note' => Str::limit($reason, 190), 'created_by' => Tenant::member()->id]);
                    $method === 'advance' && AdvanceMove::create(['customer_id' => $bill->customer_id, 'bill_id' => $bill->id, 'bridal_file_id' => $bill->bridal_file_id, 'amount' => $sum]);
                }
            }
            $sums = LedgerLine::where(['ref_type' => 'bill', 'ref_id' => $bill->id])->groupBy('account')->selectRaw('account, sum(amount) as total')->pluck('total', 'account');
            Journal::post($bill->branch_id, $day, 'bill', $bill->id, $sums->map(fn ($sum): int => -(int) $sum)->all());
            foreach ($bill->items->whereNotNull('product_id') as $item) {
                $qty = $item->qty - $bill->refunds->where('bill_item_id', $item->id)->where('restocked', true)->sum('qty');
                $qty > 0 && $this->putBack($bill, $item, $qty, 'void', $day);
            }
            app(Commission::class)->void($bill, $day);
            app(Materials::class)->void($bill, $day);
            $bill->update(['status' => 'void', 'voided_by' => Tenant::member()->id, 'voided_at' => now(), 'void_reason' => $reason]);
            $bill->bridal_file_id && app(Bridal::class)->settle($bill->bridal_file_id);
            Audits::note('bill.void', "#{$bill->number}", ['total' => $bill->total, 'reason' => $reason]);
            Tenant::salon()->setting('alerts')['void'] && Notices::tell('void', ['bill_id' => $bill->id, 'number' => $bill->number, 'amount' => $bill->total, 'reason' => $reason]);

            return $bill;
        }, 4);
    }

    // ------------------------------------------------------------------ inside

    /** @return array{0: list<array<string, mixed>>, 1: int, 2: int} the lines, their sum at list prices and what was taken off in the prices */
    private function lines(array $items, array $extra, int $agreed, ?Customer $customer, Carbon $at): array
    {
        $taken = [];
        $services = Service::with('prices')->findMany(array_filter(array_column($items, 'service_id')))->keyBy('id');
        $products = Product::findMany(array_filter(array_column($items, 'product_id')))->keyBy('id');
        $people = Member::findMany(collect($items)->pluck('staff')->flatten(1)->pluck('member_id')->filter()->unique())->keyBy('id');
        [$lines, $list, $given] = [[], 0, 0];
        foreach (array_values($items) as $n => $item) {
            $qty = max(1, (int) ($item['qty'] ?? 1));
            $staff = [];
            if (isset($item['service_id'])) {
                $service = $services[$item['service_id']] ?? throw new Refused('GONE', 'সার্ভিসটি আর নেই।', 'That service is no longer there.');
                $staff = $this->staff($item['staff'] ?? [], $people, $service->name);
                $level = $people[$staff[0]['member_id']]->level;
                $fixed = $n < $agreed ? $item['unit_price'] : $service->priceFor((string) ($item['length'] ?? ''), $level);
                $line = ['kind' => 'service', 'service_id' => $service->id, 'product_id' => null, 'name' => $service->name, 'length' => $item['length'] ?? null];
                if (isset($item['pass_item_id'])) {
                    // Paid already with a package: worth its part of the price of that.
                    $fixed = $item['unit_price'] = app(Club::class)->cover((int) $item['pass_item_id'], $customer, $service->id, $at, $taken);
                    [$qty, $line['pass_item_id']] = [1, (int) $item['pass_item_id']];
                }
            } else {
                $product = $products[$item['product_id'] ?? 0] ?? throw new Refused('GONE', 'পণ্যটি আর নেই।', 'That product is no longer there.');
                if ($product->purpose === 'work') {
                    throw new Refused('NOT_FOR_SALE', "\"{$product->name}\" শুধু কাজে ব্যবহারের পণ্য।", "\"{$product->name}\" is only for use at work.");
                }
                $staff = ($item['staff'] ?? []) === [] ? [] : $this->staff($item['staff'], $people, $product->name);
                $fixed = $product->price;
                $line = ['kind' => 'product', 'service_id' => null, 'product_id' => $product->id, 'product' => $product, 'name' => $product->name];
            }
            $price = (int) ($item['unit_price'] ?? $fixed ?? throw new Refused('NO_PRICE', "\"{$line['name']}\"-এর দাম লিখুন।", "Enter a price for \"{$line['name']}\"."));
            $list += $qty * ($fixed ?? $price);
            $given += $qty * max(0, ($fixed ?? $price) - $price);
            $lines[] = $line + ['qty' => $qty, 'list_price' => $fixed, 'unit_price' => $price, 'gross' => $qty * $price, 'discount' => 0, 'staff' => $staff];
        }
        foreach ($extra as $one) {
            $list += $one['list'] ?? $one['price'];
            $given += max(0, ($one['list'] ?? $one['price']) - $one['price']);
            $one['price'] > 0 && $lines[] = (isset($one['sold']) ? ['sold' => $one['sold']] : []) + ['kind' => $one['kind'], 'service_id' => null, 'product_id' => null, 'name' => $one['name'], 'qty' => 1, 'list_price' => $one['list'] ?? $one['price'], 'unit_price' => $one['price'], 'gross' => $one['price'], 'discount' => 0, 'staff' => []];
        }
        if ($lines === []) {
            throw new Refused('EMPTY', 'বিলে অন্তত একটি সার্ভিস বা পণ্য লাগবে।', 'A bill needs at least one service or product.');
        }

        return [$lines, $list, $given];
    }

    /**
     * The VAT of each line, and how much of it comes on top. What is paid before the service is taxed with the service.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return array{0: list<array<string, mixed>>, 1: int, 2: int}
     */
    private function vat(array $lines, bool $settled): array
    {
        $rule = Tenant::salon()->setting('vat');
        $rate = $rule['on'] ? (int) $rule['rate'] : 0;
        foreach ($lines as &$line) {
            $net = in_array($line['kind'], ['service', 'product', 'travel', 'rental'], true) ? $line['gross'] - $line['discount'] : 0;
            $inside = $settled || $rule['inside'] || ($line['pass_item_id'] ?? null);
            $line['vat'] = $inside ? $net - intdiv($net * 10000 + intdiv(10000 + $rate, 2), 10000 + $rate) : Split::part($net, $rate);
            $line['added'] = $inside ? 0 : $line['vat'];
        }

        return [$lines, array_sum(array_column($lines, 'vat')), array_sum(array_column($lines, 'added'))];
    }

    /** @return list<array{member_id: int, share: int}> */
    private function staff(array $staff, $people, string $what): array
    {
        $staff = array_values(array_filter($staff, fn (array $one): bool => isset($people[$one['member_id'] ?? 0])));
        if ($staff === []) {
            throw new Refused('WHO_DID', "\"{$what}\" কে করেছেন, বাছুন।", "Choose who did \"{$what}\".");
        }
        $shares = count($staff) === 1 ? [10000] : array_map(fn (array $one): int => (int) ($one['share'] ?? 0), $staff);
        if (array_sum($shares) !== 10000 || min($shares) <= 0 || count(array_unique(array_column($staff, 'member_id'))) !== count($staff)) {
            throw new Refused('SHARES', "\"{$what}\"-এর স্টাফের ভাগ মিলে ১০০% হতে হবে।", "The shares for \"{$what}\" must add up to 100%.");
        }

        return array_map(fn (array $one, int $share): array => ['member_id' => (int) $one['member_id'], 'share' => $share], $staff, $shares);
    }

    public function checkLimit(Member $maker, int $list, int $given): void
    {
        $limit = $maker->role === 'owner' ? null : (int) (Tenant::salon()->setting('discount_limit')[$maker->role] ?? 0);
        if ($limit !== null && $given * 10000 > $limit * $list) {
            $percent = rtrim(rtrim(number_format($limit / 100, 2), '0'), '.');
            throw new Refused('DISCOUNT_LIMIT', "আপনি সর্বোচ্চ {$percent}% ছাড় দিতে পারেন।", "You can give at most {$percent}% off.", 403, ['limit' => $limit]);
        }
    }

    /** The tips come out of the money first, never out of an advance. */
    private function receive(Bill $bill, array $payments, int $tip, string $day): void
    {
        usort($payments, fn (array $a, array $b): int => isset(Journal::STORED[$a['method']]) <=> isset(Journal::STORED[$b['method']]));
        foreach ($payments as $payment) {
            $forTip = isset(Journal::STORED[$payment['method']]) ? 0 : min($tip, $payment['amount']);
            $tip -= $forTip;
            $forTip > 0 && $this->pay($bill, ['amount' => $forTip] + $payment, 'tip', $day);
            $payment['amount'] > $forTip && $this->pay($bill, ['amount' => $payment['amount'] - $forTip] + $payment, 'bill', $day, $forTip === 0);
        }
    }

    private function pay(Bill $bill, array $payment, string $kind, string $day, bool $check = true): Payment
    {
        [$method, $amount] = [$payment['method'], $payment['amount']];
        if ($method === 'advance') {
            $bill->customer_id && Customer::whereKey($bill->customer_id)->lockForUpdate()->first();
            if ($bill->customer_id === null || ($amount > 0 && $amount > Customer::findOrFail($bill->customer_id)->advance($bill->bridal_file_id))) {
                throw new Refused('NO_ADVANCE', 'কাস্টমারের এত অগ্রিম জমা নেই।', 'The customer does not have that much in advance.');
            }
            AdvanceMove::create(['customer_id' => $bill->customer_id, 'booking_id' => $bill->booking_id, 'bill_id' => $bill->id, 'bridal_file_id' => $bill->bridal_file_id, 'amount' => -$amount]);
        } elseif ($method === 'gift') {
            app(Club::class)->payWith((string) ($payment['code'] ?? ''), $bill, $amount);
        } elseif ($amount > 0 && $check) {
            $this->freshTrx($method, $payment['trx'] ?? null);
        }
        $made = Payment::create(['uuid' => $payment['uuid'] ?? (string) Str::uuid(), 'branch_id' => $bill->branch_id, 'customer_id' => $bill->customer_id, 'bill_id' => $bill->id, 'booking_id' => $bill->booking_id, 'bridal_file_id' => $bill->bridal_file_id, 'kind' => $kind,
            'method' => $method, 'amount' => $amount, 'trx' => $payment['trx'] ?? null, 'day' => $day, 'note' => isset($payment['note']) ? Str::limit($payment['note'], 190) : null, 'created_by' => Tenant::member()->id]);
        Journal::post($bill->branch_id, $day, 'bill', $bill->id, [Journal::STORED[$method] ?? $method => $amount, 'receivable' => -$amount]);

        return $made;
    }

    /** One TrxID is one payment. */
    private function freshTrx(string $method, ?string $trx): void
    {
        if (filled($trx) && Payment::where(['method' => $method, 'trx' => $trx])->where('amount', '>', 0)->exists()) {
            throw new Refused('TRX_USED', "TrxID {$trx} আগেই ব্যবহার হয়েছে।", "TrxID {$trx} was already used.", 409);
        }
    }

    private function putBack(Bill $bill, BillItem $item, int $qty, string $kind, string $day): void
    {
        $product = Product::findOrFail($item->product_id);
        app(Stock::class)->putBack($product, $bill->branch_id, 1000 * $product->pack * $qty, $kind, 'bill', $bill->id, $day);
    }

    private function mustStand(Bill $bill): void
    {
        if ($bill->status === 'void') {
            throw new Refused('VOID', 'এই বিল বাতিল করা হয়েছে।', 'This bill is void.');
        }
    }
}
