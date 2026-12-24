<?php

namespace App\Services;

use App\Exceptions\Refused;
use App\Models\AdvanceMove;
use App\Models\Area;
use App\Models\Bill;
use App\Models\Booking;
use App\Models\BookingItem;
use App\Models\Branch;
use App\Models\BridalAccept;
use App\Models\BridalEvent;
use App\Models\BridalFile;
use App\Models\BridalItem;
use App\Models\Member;
use App\Models\Service;
use App\Support\Audits;
use App\Support\Counter;
use App\Support\Split;
use App\Support\Tenant;
use App\Support\Texts;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The file of a bride: the quotation, what she agreed to and when, the bookings of her days, and the money.
 *
 * A quotation holds no time. Booking the file makes one booking for each event, and each event gets its own bill on its day, so money
 * paid before stays a debt of the salon until that event.
 */
class Bridal
{
    public const KINDS = ['trial' => 'ট্রায়াল', 'mehedi' => 'মেহেদি', 'holud' => 'হলুদ', 'akd' => 'আকদ', 'wedding' => 'বিয়ে', 'reception' => 'বউভাত', 'other' => 'অন্য অনুষ্ঠান'];

    /** The days that take a whole team, and that count for the limit of brides a day. */
    public const BIG = ['holud', 'akd', 'wedding', 'reception'];

    private const ALL = ['customer', 'events.items.bookingItem', 'events.items.service.prices', 'events.area', 'events.booking.bills.payments', 'events.booking.bills.refunds', 'events.booking.items', 'events.booking.visit.checks', 'dues', 'checks', 'accepts', 'photos', 'package'];

    private readonly Bookings $bookings;

    public function __construct()
    {
        $this->bookings = new Bookings(file: true);
    }

    public static function load(BridalFile $file): BridalFile
    {
        return $file->load(self::ALL);
    }

    // ------------------------------------------------------------------ the quotation

    /**
     * Makes a file, or puts the whole of it anew. An event that is done stays as it was. In a booked file the bookings follow.
     *
     * @param  array<string, mixed>  $in  customer_id, package_id, discount, terms, note, valid_until, dues, events
     */
    public function save(?BridalFile $file, array $in): BridalFile
    {
        return DB::transaction(function () use ($file, $in): BridalFile {
            if ($file === null) {
                if ($same = BridalFile::where('uuid', $in['uuid'])->first()) {
                    return self::load($same);
                }
                $file = BridalFile::create(['uuid' => $in['uuid'], 'branch_id' => Tenant::branch()->id, 'number' => Counter::next('bridal'), 'customer_id' => $in['customer_id'], 'status' => 'quote', 'terms' => $in['terms'], 'created_by' => Tenant::member()->id]);
                foreach (Tenant::salon()->setting('bridal_checks') as $text) {
                    $file->checks()->create(['text' => $text]);
                }
            } else {
                $file = $this->lock($file, $in['version'] ?? null);
                if (! in_array($file->status, ['quote', 'booked'], true)) {
                    throw new Refused('CLOSED', 'শেষ বা বাতিল হওয়া ফাইল বদলানো যায় না।', 'A finished or cancelled file cannot be changed.');
                }
                $in['customer_id'] !== $file->customer_id && ($file->status === 'booked' || $file->held()) && throw new Refused('CUSTOMER', 'টাকা নেওয়ার বা বুক করার পর কাস্টমার বদলানো যায় না।', 'The customer cannot be changed after booking or payment.');
            }
            self::load($file);
            $before = $file->wasRecentlyCreated ? [0, 0] : $this->given($file);
            $file->fill(['customer_id' => $in['customer_id'], 'bridal_package_id' => $in['package_id'] ?? null, 'discount' => $in['discount'] ?? 0, 'terms' => $in['terms'], 'note' => $in['note'] ?? null, 'valid_until' => $in['valid_until'] ?? null,
                'version' => $file->wasRecentlyCreated ? 1 : $file->version + 1])->save();
            $this->events($file, $in['events']);
            self::load($file->unsetRelations());

            $sums = self::amounts($file);
            $file->dues()->delete();
            foreach ($in['dues'] ?? [] as $due) {
                $file->dues()->create(['day' => $due['day'], 'amount' => $due['amount']]);
            }
            if (($in['dues'] ?? []) !== [] && array_sum(array_column($in['dues'], 'amount')) !== array_sum(array_column($sums, 'total'))) {
                throw new Refused('DUES', 'কিস্তিগুলোর যোগফল মোট টাকার সমান নয়।', 'The instalments do not add up to the total.');
            }
            [$list, $given] = $this->given($file);
            // Somebody with a lower limit may change the date in a file that the owner gave a bigger discount.
            if ($given * max(1, $before[0]) > $before[1] * $list) {
                app(Billing::class)->checkLimit(Tenant::member(), $list, $given);
            }
            if ($file->status === 'booked') {
                $this->limit($file);
                $this->hold($file);
            }

            return self::load($file->unsetRelations());
        }, 4);
    }

    /** @param list<array<string, mixed>> $events */
    private function events(BridalFile $file, array $events): void
    {
        $services = Service::findMany(collect($events)->pluck('items')->flatten(1)->pluck('service_id')->unique())->keyBy('id');
        $keep = [];
        foreach ($events as $in) {
            $event = isset($in['id']) ? ($file->events->find($in['id']) ?? throw new Refused('GONE', 'অনুষ্ঠানটি আর নেই। পাতাটি আবার খুলুন।', 'That event is no longer there. Open the page again.')) : null;
            if ($event && self::isClosed($event)) {
                $keep[] = $event->id;

                continue;
            }
            $home = (bool) ($in['at_home'] ?? false);
            $area = $home && isset($in['area_id']) ? Area::findOrFail($in['area_id']) : null;
            $row = ['kind' => $in['kind'], 'starts_at' => Carbon::parse($in['starts_at']), 'ready_at' => isset($in['ready_at']) ? Carbon::parse($in['ready_at']) : null, 'at_home' => $home, 'area_id' => $area?->id,
                'address' => $home ? ($in['address'] ?? null) : null, 'charge' => $home ? (int) ($in['charge'] ?? $area?->charge ?? 0) : 0, 'note' => $in['note'] ?? null];
            $event ? $event->update($row) : $event = $file->events()->create($row);
            $keep[] = $event->id;
            $event->items()->delete();
            foreach ($in['items'] as $item) {
                $service = $services[$item['service_id']] ?? throw new Refused('GONE', 'সার্ভিসটি আর নেই।', 'That service is no longer there.');
                $event->items()->create(['service_id' => $service->id, 'name' => $service->name, 'for_whom' => $item['for_whom'] ?? null, 'price' => $item['price'], 'member_id' => $item['member_id'] ?? null, 'minutes' => $item['minutes'] ?? $service->work_min,
                    'starts_at' => isset($item['starts_at']) ? Carbon::parse($item['starts_at']) : null]);
            }
        }
        foreach ($file->events->whereNotIn('id', $keep) as $event) {
            if (self::isClosed($event)) {
                throw new Refused('EVENT_DONE', 'যে অনুষ্ঠানের কাজ হয়ে গেছে তা বাদ দেওয়া যায় না।', 'An event that is done cannot be taken out.');
            }
            $event->booking && $this->bookings->to($event->booking, 'cancelled', 'ব্রাইডাল ফাইল থেকে বাদ');
            $event->delete();
        }
    }

    /** Whether the work of an event is done. Then neither its services nor its prices change. */
    public static function isClosed(BridalEvent $event): bool
    {
        return in_array($event->booking?->status, ['serving', 'done'], true) || $event->bill() !== null;
    }

    /** What the file costs at list or package prices, and how much of that is given away. @return array{0: int, 1: int} */
    private function given(BridalFile $file): array
    {
        $package = collect($file->package->items ?? [])->keyBy(fn (array $i): string => $i['event'].$i['service_id']);
        $members = Member::findMany($file->events->pluck('items')->flatten()->pluck('member_id')->filter())->keyBy('id');
        [$list, $given] = [0, $file->discount];
        foreach ($file->events as $event) {
            foreach ($event->items as $item) {
                $fixed = $package[$event->kind.$item->service_id]['price'] ?? $item->service->priceFor('', $members[$item->member_id]->level ?? '') ?? $item->price;
                $list += $fixed;
                $given += max(0, $fixed - $item->price);
            }
            $list += max($event->charge, $event->area->charge ?? 0);
            $given += max(0, ($event->area->charge ?? 0) - $event->charge);
        }

        return [$list, $given];
    }

    /**
     * What each event costs. A bill that stands says it for its event; the others share the rest of the discount by what they cost.
     *
     * @return array<int, array{gross: int, discount: int, charge: int, total: int, due: int, bill_id: ?int}> by the id of the event
     */
    public static function amounts(BridalFile $file): array
    {
        [$sums, $open, $left] = [[], [], $file->discount];
        foreach ($file->events as $event) {
            if ($bill = $event->bill()) {
                $sums[$event->id] = ['gross' => $bill->subtotal, 'discount' => $bill->discount, 'charge' => 0, 'total' => $bill->total - $bill->refunded(), 'due' => $bill->due(), 'bill_id' => $bill->id];
                $left -= $bill->discount;
            } else {
                $open[$event->id] = $event->gross();
                $sums[$event->id] = ['gross' => $event->gross(), 'charge' => $event->charge, 'due' => 0, 'bill_id' => null];
            }
        }
        if ($left > array_sum($open) || ($left < 0 && $open !== [])) {
            throw new Refused('DISCOUNT', 'ছাড় সার্ভিসের দামের চেয়ে বেশি, অথবা আগের বিলে দেওয়া ছাড়ের চেয়ে কম।', 'The discount is more than the services cost, or less than what earlier bills already gave.');
        }
        // The share of each event is in whole taka when the prices are, so no quotation shows paisa.
        $unit = array_filter([max(0, $left), ...$open], fn (int $n): bool => $n % 100 !== 0) === [] ? 100 : 1;
        foreach (array_map(fn (int $n): int => $n * $unit, Split::by(intdiv(max(0, $left), $unit), array_map(fn (int $n): int => intdiv($n, $unit), $open))) as $id => $part) {
            $sums[$id] += ['discount' => $part, 'total' => $open[$id] - $part + $sums[$id]['charge']];
        }

        return $sums;
    }

    /** @return array{total: int, held: int, paid: int, remaining: int, over: int} */
    public static function money(BridalFile $file): array
    {
        $file->loadMissing(self::ALL);
        $live = in_array($file->status, ['quote', 'booked', 'done'], true);
        $bills = $file->bills()->with('payments', 'refunds')->where('status', 'issued')->get();
        $open = $live ? array_sum(array_column(array_filter(self::amounts($file), fn (array $sum): bool => $sum['bill_id'] === null), 'total')) : 0;
        [$billed, $due, $held] = [$bills->sum(fn (Bill $b): int => $b->total - $b->refunded()), $bills->sum(fn (Bill $b): int => $b->due()), $file->held()];

        return ['total' => $billed + $open, 'held' => $held, 'paid' => $billed - $due + $held, 'remaining' => max(0, $open + $due - $held), 'over' => max(0, $held - $open)];
    }

    // ------------------------------------------------------------------ what was agreed

    /** Everything the customer says yes to, in words, as it is at this moment. @return array<string, mixed> */
    public static function agreement(BridalFile $file): array
    {
        $sums = self::amounts($file);

        return [
            'salon' => Tenant::salon()->name, 'number' => $file->number, 'customer' => $file->customer->name,
            'events' => $file->events->map(fn (BridalEvent $e): array => ['what' => self::KINDS[$e->kind], 'day' => ($e->booking ?? $e)->starts_at->format('Y-m-d'), 'at_home' => $e->at_home,
                'services' => $e->items->map(fn (BridalItem $i): array => ['name' => $i->name, 'for' => $i->for_whom, 'price' => $i->price])->all(), 'travel' => $e->charge])->all(),
            'discount' => $file->discount, 'total' => array_sum(array_column($sums, 'total')),
            'instalments' => $file->dues->map(fn ($d): array => ['day' => $d->day->format('Y-m-d'), 'amount' => $d->amount])->all(), 'terms' => ['cancel' => $file->terms['cancel'] ?? '', 'change' => $file->terms['change'] ?? '', 'refund' => $file->terms['refund'] ?? ''],
        ];
    }

    private static function hash(array $agreement): string
    {
        // A name that was spelled wrong is not another agreement.
        return hash('sha256', json_encode(array_diff_key($agreement, ['salon' => 1, 'customer' => 1]), JSON_UNESCAPED_UNICODE));
    }

    /** The last yes, and whether it is a yes to the file as it is now. @return array{name: string, how: string, at: string, current: bool}|null */
    public static function accepted(BridalFile $file): ?array
    {
        $last = $file->accepts->first();

        return $last ? ['name' => $last->name, 'how' => $last->how, 'at' => $last->created_at->format('Y-m-d\TH:i'),
            // After a bill or a cancellation the sums are no longer those of the quotation, and nothing is left to agree to.
            'current' => ! in_array($file->status, ['quote', 'booked'], true) || $file->events->contains(fn (BridalEvent $e) => $e->bill() !== null) || hash_equals($last->hash, self::hash(self::agreement($file)))] : null;
    }

    public function accept(BridalFile $file, string $name, string $how): BridalAccept
    {
        return DB::transaction(function () use ($file, $name, $how): BridalAccept {
            $file = self::load($this->lock($file));
            if (! in_array($file->status, ['quote', 'booked'], true)) {
                throw new Refused('CLOSED', 'এই কোটেশন আর চালু নেই।', 'This quotation is no longer open.');
            }
            if ($file->status === 'quote' && $file->valid_until?->isBefore(today())) {
                throw new Refused('TOO_OLD', 'কোটেশনের মেয়াদ শেষ হয়েছে। পার্লারের সাথে যোগাযোগ করুন।', 'This quotation has run out. Please contact the salon.');
            }
            if (self::accepted($file)['current'] ?? false) {
                return $file->accepts->first();
            }
            $agreement = self::agreement($file);

            return $file->accepts()->create(['name' => $name, 'how' => $how, 'member_id' => $how === 'counter' ? Tenant::member()?->id : null, 'hash' => self::hash($agreement), 'agreed' => $agreement]);
        }, 4);
    }

    // ------------------------------------------------------------------ the days

    /** From quotation to bookings: every event takes its people and chairs, or none does. */
    public function book(BridalFile $file, ?int $version = null): BridalFile
    {
        return DB::transaction(function () use ($file, $version): BridalFile {
            $file = self::load($this->lock($file, $version));
            if ($file->status === 'booked') {
                return $file;
            }
            if ($file->status !== 'quote') {
                throw new Refused('CLOSED', 'শেষ বা বাতিল হওয়া ফাইল বুক করা যায় না।', 'A finished or cancelled file cannot be booked.');
            }
            if (! (self::accepted($file)['current'] ?? false)) {
                throw new Refused('NOT_ACCEPTED', 'আগে কাস্টমারের সম্মতি লাগবে। কোটেশনের লিংক পাঠান, অথবা সামনে থাকলে সম্মতি লিখে নিন।', 'The customer has to agree first. Send the link of the quotation, or write the consent down if they are here.');
            }
            $this->limit($file);
            $file->update(['status' => 'booked', 'booked_at' => now(), 'version' => $file->version + 1]);
            $this->hold($file);

            return self::load($file->unsetRelations());
        }, 4);
    }

    /** Brings the bookings in line with the events. */
    private function hold(BridalFile $file): void
    {
        foreach ($file->events as $event) {
            if (self::isClosed($event)) {
                continue;
            }
            if ($event->starts_at->isBefore(today())) {
                throw new Refused('PAST', self::KINDS[$event->kind].'-এর তারিখ পেরিয়ে গেছে।', 'The date of an event has passed.');
            }
            $items = $event->items->map(fn (BridalItem $i): array => array_filter(['service_id' => $i->service_id, 'member_id' => $i->member_id, 'price' => $i->price, 'work_min' => $i->minutes, 'start' => $i->starts_at], fn ($v) => $v !== null))->all();
            $head = ['start' => $event->starts_at, 'note' => trim('ব্রাইডাল: '.self::KINDS[$event->kind].($event->note ? "। {$event->note}" : '')),
                'home' => $event->at_home ? ['area_id' => $event->area_id, 'address' => (string) $event->address, 'travel_min' => $event->area->travel_min ?? 0, 'charge' => $event->charge] : null];
            try {
                $booking = $event->booking
                    ? $this->bookings->change($event->booking, $head, $items)
                    : $this->bookings->create($head + ['branch' => Branch::findOrFail($file->branch_id), 'customer' => $file->customer, 'source' => 'bridal', 'status' => 'confirmed'], $items);
            } catch (Refused $e) {
                throw $e->reason === 'BUSY' ? new Refused('BUSY', self::KINDS[$event->kind].' ('.Texts::time($event->starts_at).'): এই সময়ে দরকারি স্টাফ বা চেয়ার খালি নেই।', "{$event->starts_at->format('j M, H:i')}: the people or chairs that are needed are not free.", 409, ['event_id' => $event->id]) : $e;
            }
            $event->update(['booking_id' => $booking->id]);
            // Rows are made in the order of the services, so the numbers match them.
            foreach (BookingItem::where('booking_id', $booking->id)->orderBy('id')->pluck('id') as $n => $id) {
                $event->items[$n]->update(['booking_item_id' => $id]);
            }
        }
    }

    /** No more brides on a day than the salon takes. The branch is locked, so two files cannot take the last place together. */
    private function limit(BridalFile $file): void
    {
        $most = Tenant::salon()->setting('bridal_per_day');
        if ($most === null) {
            return;
        }
        Branch::whereKey($file->branch_id)->lockForUpdate()->first();
        foreach ($file->events->whereIn('kind', self::BIG)->map(fn (BridalEvent $e): string => $e->starts_at->format('Y-m-d'))->unique() as $day) {
            if (self::brides($file->branch_id, $day, $file->id) >= $most) {
                throw new Refused('DAY_FULL', Texts::digits(Carbon::parse($day)->locale('bn')->isoFormat('D MMMM')).' তারিখে আর ব্রাইড নেওয়া যাবে না। এক দিনে সর্বোচ্চ '.Texts::digits($most).' জন।', "No more brides on $day. The limit is $most a day.", 409, ['day' => $day]);
            }
        }
    }

    public static function brides(int $branch, string $day, ?int $except = null): int
    {
        return BridalEvent::whereIn('kind', self::BIG)->whereDate('starts_at', $day)->whereHas('file', fn ($q) => $q->where('branch_id', $branch)->whereIn('status', ['booked', 'done'])->when($except, fn ($q) => $q->whereKeyNot($except)))->distinct()->count('bridal_file_id');
    }

    // ------------------------------------------------------------------ the money

    /** Takes an instalment. Only after the terms were accepted, so nobody has paid under terms they never saw. */
    public function pay(BridalFile $file, string $uuid, string $method, int $amount, ?string $trx): void
    {
        if ($file->accepts()->doesntExist()) {
            throw new Refused('NOT_ACCEPTED', 'টাকা নেওয়ার আগে কাস্টমারের সম্মতি লাগবে।', 'The customer has to agree before paying.');
        }
        app(Billing::class)->payFile($file, $uuid, $method, $amount, $trx);
    }

    /** Fills a bill with what was agreed for this event. More lines, such as a product, may follow. @param array<string, mixed> $in @return array<string, mixed> */
    public function agreed(BridalEvent $event, array $in): array
    {
        $file = self::load(BridalFile::whereKey($event->bridal_file_id)->lockForUpdate()->firstOrFail());
        $event = $file->events->find($event->id);
        $sum = self::amounts($file)[$event->id];
        $sent = array_values($in['items']);
        $items = [];
        foreach ($event->items as $n => $item) {
            // Who really did it may differ from the plan; the service and its price do not.
            $staff = ($sent[$n]['service_id'] ?? null) === $item->service_id ? ($sent[$n]['staff'] ?? []) : [];
            $items[] = ['service_id' => $item->service_id, 'qty' => 1, 'unit_price' => $item->price, 'staff' => $staff ?: [['member_id' => $item->bookingItem?->member_id ?? $item->member_id]]];
        }

        return ['items' => [...$items, ...array_slice($sent, count($items))], 'agreed' => count($items), 'discount' => $sum['discount'], 'discount_reason' => $sum['discount'] ? 'ব্রাইডাল কোটেশন নং '.Texts::digits($file->number) : null,
            'customer_id' => $file->customer_id, 'bridal_file_id' => $file->id, 'extra' => $sum['charge'] ? [['kind' => 'travel', 'name' => 'যাতায়াত', 'price' => $sum['charge']]] : []] + $in;
    }

    /** A file is done when every event has its bill, and open again when one of the bills is void. */
    public function settle(int $id): void
    {
        $file = BridalFile::with('events.booking.bills')->findOrFail($id);
        if (in_array($file->status, ['booked', 'done'], true)) {
            $file->update(['status' => $file->events->every(fn (BridalEvent $e) => $e->bill() !== null) ? 'done' : 'booked']);
        }
    }

    /**
     * Cancels what is not done yet. Of the money that is held, one part may be kept as a fee by the terms, which makes a bill, and one
     * part be given back. What is left stays with the customer as an ordinary advance.
     */
    public function cancel(BridalFile $file, string $reason, int $keep, int $return, string $method, string $uuid): BridalFile
    {
        return DB::transaction(function () use ($file, $reason, $keep, $return, $method, $uuid): BridalFile {
            $file = self::load($this->lock($file));
            if ($file->status === 'cancelled') {
                return $file;
            }
            if ($file->status === 'done' || $file->events->contains(fn (BridalEvent $e) => self::isClosed($e) && $e->bill() === null)) {
                throw new Refused('BILL_FIRST', 'যে অনুষ্ঠানের কাজ হয়ে গেছে, আগে তার বিল করুন।', 'Make the bill of the event that is done first.');
            }
            $held = $file->held();
            if ($keep + $return > $held) {
                throw new Refused('TOO_MUCH', 'জমা টাকার চেয়ে বেশি রাখা বা ফেরত দেওয়া যায় না।', 'You cannot keep or return more than what is held.');
            }
            foreach ($file->events as $event) {
                $event->bill() === null && $event->booking && $event->booking->status !== 'cancelled' && $this->bookings->to($event->booking, 'cancelled', $reason);
            }
            $file->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => Str::limit($reason, 190), 'version' => $file->version + 1]);
            $keep > 0 && app(Billing::class)->issue(Branch::findOrFail($file->branch_id), ['uuid' => $uuid, 'customer_id' => $file->customer_id, 'bridal_file_id' => $file->id, 'items' => [], 'extra' => [['kind' => 'fee', 'name' => 'ব্রাইডাল বাতিল ফি, ফাইল নং '.Texts::digits($file->number), 'price' => $keep]],
                'payments' => [['method' => 'advance', 'amount' => $keep]]]);
            $return > 0 && app(Billing::class)->returnAdvance($file->customer, (string) Str::uuid(), $method, $return, $reason, $file);
            if ($rest = $held - $keep - $return) {
                AdvanceMove::create(['customer_id' => $file->customer_id, 'bridal_file_id' => $file->id, 'amount' => -$rest]);
                AdvanceMove::create(['customer_id' => $file->customer_id, 'amount' => $rest]);
            }
            Audits::note('bridal.cancel', "#{$file->number}", ['reason' => $reason, 'held' => $held, 'kept' => $keep, 'returned' => $return]);

            return self::load($file->unsetRelations());
        }, 4);
    }

    private function lock(BridalFile $file, ?int $version = null): BridalFile
    {
        $fresh = BridalFile::whereKey($file->id)->lockForUpdate()->firstOrFail();
        if ($version !== null && $version !== $fresh->version) {
            throw new Refused('CHANGED', 'অন্য ডিভাইস থেকে ফাইলটি এইমাত্র বদলানো হয়েছে। নতুন অবস্থা দেখে আবার চেষ্টা করুন।', 'Another device just changed this file. Look at it again and retry.', 409);
        }

        return $fresh;
    }
}
