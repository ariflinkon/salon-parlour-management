<?php

namespace App\Services;

use App\Exceptions\Refused;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Rental;
use App\Models\RentalItem;
use App\Models\RentalMove;
use App\Support\Audits;
use App\Support\Counter;
use App\Support\Tenant;
use App\Support\Texts;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Jewellery and dresses for rent. The rent is a bill when the things go out; the deposit is a debt of the salon until they are back. */
class Renting
{
    public function __construct(private readonly Billing $billing) {}

    /** @param array<string, mixed> $in uuid, from_day, to_day, deposit, note, bridal_file_id, items: [{rental_item_id, price}] */
    public function book(Customer $customer, array $in): Rental
    {
        return DB::transaction(function () use ($customer, $in): Rental {
            if ($same = Rental::where('uuid', $in['uuid'])->first()) {
                return $same;
            }
            $rental = Rental::create(['uuid' => $in['uuid'], 'branch_id' => Tenant::branch()->id, 'customer_id' => $customer->id, 'bridal_file_id' => $in['bridal_file_id'] ?? null, 'number' => Counter::next('rental'), 'from_day' => $in['from_day'], 'to_day' => $in['to_day'], 'status' => 'booked',
                'charge' => array_sum(array_column($in['items'], 'price')), 'deposit' => $in['deposit'], 'note' => $in['note'] ?? null, 'created_by' => Tenant::member()?->id]);
            foreach ($in['items'] as $item) {
                $rental->lines()->create(['rental_item_id' => $item['rental_item_id'], 'price' => $item['price']]);
            }
            $this->hold($rental, Carbon::parse($in['from_day']), Carbon::parse($in['to_day']));

            return $rental;
        }, 4);
    }

    /** The things leave the salon: the rent is billed, the deposit is taken. @param array<string, mixed> $in payments, deposit: {uuid, method, amount, trx} */
    public function handOut(Rental $rental, array $in): Rental
    {
        return DB::transaction(function () use ($rental, $in): Rental {
            $rental = $this->locked($rental, 'booked');
            $bill = null;
            if ($rental->charge > 0) {
                $names = $rental->lines->map(fn ($l): string => $l->item->name)->implode(', ');
                $bill = $this->billing->issue(Branch::findOrFail($rental->branch_id), ['uuid' => $rental->uuid, 'customer_id' => $rental->customer_id, 'items' => [], 'payments' => $in['payments'] ?? [],
                    'extra' => [['kind' => 'rental', 'name' => Str::limit('ভাড়া নং '.Texts::digits($rental->number).': '.$names, 110), 'price' => $rental->charge]]]);
            }
            if (($in['deposit']['amount'] ?? 0) > 0) {
                $this->money($rental, 'deposit', $in['deposit']['method'], $in['deposit']['amount'], $in['deposit']['trx'] ?? null);
            }
            $rental->update(['status' => 'out', 'out_at' => now(), 'bill_id' => $bill?->id]);

            return $rental;
        }, 4);
    }

    /**
     * The things are back. What was damaged, lost or late is taken from the deposit first; what is more becomes a bill that is due.
     *
     * @param  array<string, mixed>  $in  lines: [{id, state, note}], charge, method, trx
     */
    public function takeBack(Rental $rental, array $in): Rental
    {
        return DB::transaction(function () use ($rental, $in): Rental {
            $rental = $this->locked($rental, 'out');
            $states = array_column($in['lines'], null, 'id');
            foreach ($rental->lines as $line) {
                $one = $states[$line->id] ?? throw new Refused('LINES', 'প্রতিটি জিনিসের অবস্থা দিন।', 'Say for each thing how it came back.');
                $line->update(['state' => $one['state'], 'note' => $one['note'] ?? null]);
                $one['state'] === 'lost' && RentalItem::whereKey($line->rental_item_id)->update(['is_active' => false]);
            }
            $held = $this->held($rental);
            $charge = (int) ($in['charge'] ?? 0);
            $keep = min($held, $charge);
            $keep > 0 && $this->money($rental, 'keep', null, -$keep);
            $held > $keep && $this->money($rental, 'return', $in['method'], $keep - $held, $in['trx'] ?? null);
            $charge > $keep && $this->billing->issue(Branch::findOrFail($rental->branch_id), ['uuid' => (string) Str::uuid(), 'customer_id' => $rental->customer_id, 'items' => [], 'extra' => [['kind' => 'fee', 'name' => 'ক্ষতিপূরণ, ভাড়া নং '.Texts::digits($rental->number), 'price' => $charge - $keep]]]);
            // Early back is free again from tomorrow; late has held the days it was out.
            DB::table('rental_days')->where('rental_id', $rental->id)->whereDate('day', '>', today())->delete();
            $rental->update(['status' => 'back', 'back_at' => now()]);
            $charge > 0 && Audits::note('rental.charge', $rental->customer->name, ['number' => $rental->number, 'charge' => $charge]);

            return $rental;
        }, 4);
    }

    /** Before anything left the salon. */
    public function cancel(Rental $rental): Rental
    {
        return DB::transaction(function () use ($rental): Rental {
            $rental = $this->locked($rental, 'booked');
            DB::table('rental_days')->where('rental_id', $rental->id)->delete();
            $rental->update(['status' => 'cancelled']);

            return $rental;
        }, 4);
    }

    /** Another last day, or before it went out also another first one. */
    public function change(Rental $rental, string $from, string $to): Rental
    {
        return DB::transaction(function () use ($rental, $from, $to): Rental {
            $rental = $this->locked($rental, $rental->status === 'out' ? 'out' : 'booked');
            $from = $rental->status === 'out' ? $rental->from_day->format('Y-m-d') : $from;
            DB::table('rental_days')->where('rental_id', $rental->id)->delete();
            $rental->update(['from_day' => $from, 'to_day' => $to]);
            $this->hold($rental, Carbon::parse($from), Carbon::parse($to));

            return $rental;
        }, 4);
    }

    public function held(Rental $rental): int
    {
        return (int) RentalMove::where('rental_id', $rental->id)->sum('amount');
    }

    private function locked(Rental $rental, string $status): Rental
    {
        $rental = Rental::with('lines.item', 'customer')->whereKey($rental->id)->lockForUpdate()->firstOrFail();
        if ($rental->status !== $status) {
            throw new Refused('STATUS', 'ভাড়ার অবস্থা এর মধ্যে বদলে গেছে। পাতাটি আবার দেখুন।', 'The rental has changed meanwhile. Look at it again.', 409);
        }

        return $rental;
    }

    /** The primary key of rental_days refuses a second customer on the same day. */
    private function hold(Rental $rental, Carbon $from, Carbon $to): void
    {
        $rows = [];
        foreach ($rental->lines()->pluck('rental_item_id') as $item) {
            for ($day = $from->copy(); $day->lte($to); $day->addDay()) {
                $rows[] = ['rental_item_id' => $item, 'day' => $day->format('Y-m-d'), 'rental_id' => $rental->id];
            }
        }
        try {
            DB::table('rental_days')->insert($rows);
        } catch (UniqueConstraintViolationException) {
            throw new Refused('RENTED', 'এই দিনগুলোতে জিনিসটি আরেকজনের কাছে ভাড়া দেওয়া আছে।', 'It is rented to somebody else on these days.', 409);
        }
    }

    private function money(Rental $rental, string $kind, ?string $method, int $amount, ?string $trx = null): void
    {
        $day = today()->format('Y-m-d');
        $move = RentalMove::create(['uuid' => (string) Str::uuid(), 'rental_id' => $rental->id, 'kind' => $kind, 'method' => $method, 'amount' => $amount, 'trx' => $trx, 'day' => $day, 'created_by' => Tenant::member()?->id]);
        Journal::post($rental->branch_id, $day, 'rental', $move->id, [$method ?? 'other_income' => $amount, 'rental_deposits' => -$amount]);
    }
}
