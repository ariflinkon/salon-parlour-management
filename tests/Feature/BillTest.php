<?php

namespace Tests\Feature;

use App\Models\Bill;
use App\Models\Customer;
use App\Models\LedgerLine;
use App\Models\Salon;
use App\Support\Split;
use App\Support\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

class BillTest extends TestCase
{
    use RefreshDatabase;

    /** The balance of the accounts, from the ledger. @return array<string, int> */
    private function accounts(Salon $salon): array
    {
        return Tenant::for($salon, fn () => LedgerLine::groupBy('account')->selectRaw('account, sum(amount) as n')->pluck('n', 'account')->map(fn ($n): int => (int) $n)->filter()->sortKeys()->all());
    }

    public function test_a_mixed_bill_with_discount_tips_and_due(): void
    {
        $salon = $this->salon();
        [$owner, $a, $b] = [$this->member($salon, 'owner'), $this->member($salon), $this->member($salon)];
        [$service, $product, $customer] = [$this->service($salon, ['price' => 200000]), $this->product($salon), $this->customer($salon)];
        $bill = $this->sell($owner, [
            ['service_id' => $service->id, 'staff' => [['member_id' => $a->id, 'share' => 7000], ['member_id' => $b->id, 'share' => 3000]]], ['product_id' => $product->id, 'qty' => 2],
        ], [['method' => 'cash', 'amount' => 150000], ['method' => 'bkash', 'amount' => 50000, 'trx' => 'ABC123']], ['customer_id' => $customer->id, 'discount' => 26000, 'discount_reason' => 'ঈদ', 'tips' => [['member_id' => $a->id, 'amount' => 10000]]])
            ->assertCreated()->assertJsonPath('bill.number', 1)->assertJsonPath('bill.subtotal', 260000)->assertJsonPath('bill.total', 234000)->assertJsonPath('bill.paid', 190000)->assertJsonPath('bill.due', 44000)->json('bill');
        $this->assertSame([180000, 54000], array_column($bill['items'], 'total'));
        $this->assertSame(['bkash' => 50000, 'cash' => 150000, 'discounts' => 26000, 'product_income' => -60000, 'receivable' => 44000, 'service_income' => -200000, 'tips_payable' => -10000], $this->accounts($salon));
        $this->assertSame(-2000, Tenant::for($salon, fn () => (int) $product->moves()->sum('qty')));

        $pay = fn (int $amount) => $this->by($owner, 'POST', "bills/{$bill['id']}/pay", ['uuid' => (string) Str::uuid(), 'method' => 'cash', 'amount' => $amount]);
        $pay(44001)->assertStatus(422);
        $pay(44000)->assertOk()->assertJsonPath('bill.due', 0);
        $this->assertArrayNotHasKey('receivable', $this->accounts($salon));
    }

    public function test_an_advance_is_a_debt_until_the_bill(): void
    {
        $salon = $this->salon();
        [$owner, $a, $service, $customer] = [$this->member($salon, 'owner'), $this->member($salon), $this->service($salon, ['price' => 200000]), $this->customer($salon)];
        $booking = $this->book($owner, [['service_id' => $service->id, 'member_id' => $a->id]], more: ['customer_id' => $customer->id])->json('booking.id');
        $this->by($owner, 'POST', "bookings/$booking/advance", ['uuid' => (string) Str::uuid(), 'method' => 'bkash', 'amount' => 50000, 'trx' => 'TRX00001'])->assertOk()->assertJsonPath('advance', 50000);
        $this->assertSame(['advances' => -50000, 'bkash' => 50000], $this->accounts($salon));
        $sell = fn (int $advance, int $cash) => $this->sell($owner, [['service_id' => $service->id, 'staff' => [['member_id' => $a->id]]]], [['method' => 'advance', 'amount' => $advance], ['method' => 'cash', 'amount' => $cash]], ['customer_id' => $customer->id, 'booking_id' => $booking]);
        $sell(60000, 140000)->assertStatus(422)->assertJsonPath('error.code', 'NO_ADVANCE');
        $this->assertSame(0, Bill::withoutGlobalScopes()->count());
        $id = $sell(50000, 150000)->assertCreated()->json('bill.id');
        $this->assertSame(['bkash' => 50000, 'cash' => 150000, 'service_income' => -200000], $this->accounts($salon));
        $this->by($owner, 'GET', "bookings/$booking")->assertJsonPath('booking.status', 'done')->assertJsonPath('booking.bill_id', $id)->assertJsonPath('booking.advance', 0);
        $sell(0, 200000)->assertStatus(409)->assertJsonPath('error.code', 'BILLED');

        // A void gives the advance back to the customer and the cash out of the drawer.
        $this->by($owner, 'POST', "bills/$id/void", ['reason' => 'ভুল বিল'])->assertOk()->assertJsonPath('bill.status', 'void');
        $this->assertSame(['advances' => -50000, 'bkash' => 50000], $this->accounts($salon));
        $this->by($owner, 'POST', "bills/$id/void", ['reason' => 'আবার'])->assertOk();
        $this->assertSame(50000, Tenant::for($salon, fn () => $customer->advance()));
        $this->by($owner, 'POST', "customers/{$customer->id}/return-advance", ['uuid' => (string) Str::uuid(), 'method' => 'bkash', 'amount' => 50000, 'reason' => 'বুকিং বাতিল'])->assertOk()->assertJsonPath('advance', 0);
        $this->assertSame([], $this->accounts($salon));
    }

    public function test_refund_lowers_the_due_first_and_brings_stock_back(): void
    {
        $salon = $this->salon();
        [$owner, $product, $customer] = [$this->member($salon, 'owner'), $this->product($salon), $this->customer($salon)];
        $bill = $this->sell($owner, [['product_id' => $product->id, 'qty' => 3]], [['method' => 'cash', 'amount' => 70000]], ['customer_id' => $customer->id])->assertJsonPath('bill.due', 20000)->json('bill');
        $refund = fn (int $qty, int $amount, ?string $uuid = null) => $this->by($owner, 'POST', "bills/{$bill['id']}/refund", ['uuid' => $uuid ?? (string) Str::uuid(), 'method' => 'cash', 'reason' => 'নষ্ট পণ্য', 'lines' => [['bill_item_id' => $bill['items'][0]['id'], 'qty' => $qty, 'amount' => $amount, 'restock' => true]]]);
        $uuid = (string) Str::uuid();
        $refund(1, 30000, $uuid)->assertOk()->assertJsonPath('bill.due', 0)->assertJsonPath('bill.paid', 60000)->assertJsonPath('bill.refunded', 30000);
        $refund(1, 30000, $uuid)->assertOk()->assertJsonPath('bill.refunded', 30000);        // sent twice
        $this->assertSame(['cash' => 60000, 'product_income' => -90000, 'refunds' => 30000], $this->accounts($salon));
        $this->assertSame(-2000, Tenant::for($salon, fn () => (int) $product->moves()->sum('qty')));
        $refund(2, 60001)->assertStatus(422);
        $refund(3, 1000)->assertStatus(422);
        $this->by($owner, 'POST', "bills/{$bill['id']}/void", ['reason' => 'সব ফেরত'])->assertOk();
        $this->assertSame([], $this->accounts($salon));
        $this->assertSame(0, Tenant::for($salon, fn () => (int) $product->moves()->sum('qty')));
    }

    public function test_limits_of_discount_and_who_may_void(): void
    {
        $salon = $this->salon();
        [$owner, $desk, $a] = [$this->member($salon, 'owner'), $this->member($salon, 'reception'), $this->member($salon)];
        $service = $this->service($salon, ['price' => 100000]);
        $sell = fn ($by, int $discount, ?int $price = null) => $this->sell($by, [['service_id' => $service->id, 'unit_price' => $price, 'staff' => [['member_id' => $a->id]]]], [['method' => 'cash', 'amount' => ($price ?? 100000) - $discount]], ['discount' => $discount]);
        $sell($desk, 10001)->assertStatus(403)->assertJsonPath('error.code', 'DISCOUNT_LIMIT');
        $sell($desk, 0, 80000)->assertStatus(403);                       // a lower price is a discount too
        $id = $sell($desk, 10000)->assertCreated()->json('bill.id');
        $sell($desk, 0, 120000)->assertCreated();
        $sell($owner, 50000)->assertCreated();
        $this->by($desk, 'POST', "bills/$id/void", ['reason' => 'ভুল'])->assertStatus(403);
        $this->by($desk, 'POST', "bills/$id/refund", [])->assertStatus(403);
    }

    public function test_bills_and_ledgers_cannot_be_changed_or_deleted(): void
    {
        $salon = $this->salon();
        [$owner, $a, $service] = [$this->member($salon, 'owner'), $this->member($salon), $this->service($salon)];
        $this->sell($owner, [['service_id' => $service->id, 'staff' => [['member_id' => $a->id]]]], [['method' => 'cash', 'amount' => 50000]])->assertCreated();
        Tenant::use($salon);
        foreach ([fn () => Bill::first()->delete(), fn () => Bill::first()->update(['total' => 1]), fn () => LedgerLine::first()->update(['amount' => 1]), fn () => LedgerLine::first()->delete()] as $try) {
            try {
                $try();
                $this->fail('It was changed.');
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }
        // Around the models, the database says no as well.
        foreach (['ledger', 'payments'] as $table) {
            foreach ([fn () => DB::table($table)->delete(), fn () => DB::table($table)->update(['amount' => 1])] as $try) {
                try {
                    $try();
                    $this->fail("$table was changed.");
                } catch (QueryException $e) {
                    $this->assertStringContainsString('append-only', $e->getMessage());
                }
            }
        }
    }

    public function test_an_offline_bill_comes_once_with_its_own_time(): void
    {
        $salon = $this->salon();
        [$desk, $a, $service] = [$this->member($salon, 'reception'), $this->member($salon), $this->service($salon)];
        $token = $this->by($desk, 'POST', 'tokens', ['uuid' => (string) Str::uuid(), 'services' => [['id' => $service->id]]])->json('token.uuid');
        $bill = ['uuid' => (string) Str::uuid(), 'token_uuid' => $token, 'offline' => true, 'issued_at' => '2026-12-23T19:30:00+06:00'];
        $send = fn () => $this->sell($desk, [['service_id' => $service->id, 'staff' => [['member_id' => $a->id]]]], [['method' => 'cash', 'amount' => 50000]], $bill);
        $id = $send()->assertCreated()->assertJsonPath('bill.issued_at', '2026-12-23T19:30')->assertJsonPath('bill.was_offline', true)->json('bill.id');
        $send()->assertCreated()->assertJsonPath('bill.id', $id);
        $this->by($desk, 'GET', 'tokens')->assertJsonPath('tokens.0.status', 'done');
        $this->assertSame(['cash' => 50000, 'service_income' => -50000], $this->accounts($salon));
    }

    public function test_refusals_leave_nothing_behind(): void
    {
        $salon = $this->salon();
        [$owner, $a, $service] = [$this->member($salon, 'owner'), $this->member($salon), $this->service($salon)];
        $open = $this->service($salon, ['price' => null]);
        $line = fn (array $more = []): array => $more + ['service_id' => $service->id, 'staff' => [['member_id' => $a->id]]];
        $this->sell($owner, [$line()], [['method' => 'cash', 'amount' => 40000]])->assertJsonPath('error.code', 'WHO_OWES');
        $this->sell($owner, [$line()], [['method' => 'cash', 'amount' => 60000]])->assertJsonPath('error.code', 'TOO_MUCH');
        $this->sell($owner, [$line(['staff' => []])], [])->assertJsonPath('error.code', 'WHO_DID');
        $this->sell($owner, [$line(['service_id' => $open->id])], [])->assertJsonPath('error.code', 'NO_PRICE');
        $this->sell($owner, [$line()], [['method' => 'bkash', 'amount' => 50000, 'trx' => 'SAME01']])->assertCreated();
        $this->sell($owner, [$line()], [['method' => 'bkash', 'amount' => 50000, 'trx' => 'SAME01']])->assertStatus(409)->assertJsonPath('error.code', 'TRX_USED');
        $this->assertSame(1, Bill::withoutGlobalScopes()->count());
        // The number of the refused bill is not lost.
        $this->sell($owner, [$line()], [['method' => 'cash', 'amount' => 50000]])->assertJsonPath('bill.number', 2);
    }

    public function test_the_sheet_of_the_day_and_the_list_of_dues(): void
    {
        $salon = $this->salon();
        [$owner, $desk, $a, $customer] = [$this->member($salon, 'owner'), $this->member($salon, 'reception'), $this->member($salon), $this->customer($salon)];
        $service = $this->service($salon);
        $items = [['service_id' => $service->id, 'staff' => [['member_id' => $a->id]]]];
        $this->sell($desk, $items, [['method' => 'cash', 'amount' => 20000]], ['customer_id' => $customer->id])->assertCreated();
        $void = $this->sell($owner, $items, [['method' => 'nagad', 'amount' => 50000]])->json('bill.id');
        $this->by($owner, 'POST', "bills/$void/void", ['reason' => 'ভুল বিল']);
        $this->by($owner, 'GET', 'day')->assertOk()->assertJsonPath('received', 20000)->assertJsonPath('income.net', 50000)->assertJsonPath('new_due', 30000)->assertJsonPath('voids', 1)->assertJsonPath('people.0.amount', 50000);
        $this->by($desk, 'GET', 'day')->assertOk()->assertJsonMissingPath('people');
        $this->by($desk, 'GET', 'day?day=2026-12-23')->assertStatus(403);
        $this->by($desk, 'GET', 'bills?due=1')->assertJsonCount(1, 'bills')->assertJsonPath('bills.0.due', 30000);
        $this->by($desk, 'GET', "customers/{$customer->id}")->assertJsonPath('customer.due', 30000);
    }

    public function test_sharing_out_never_loses_a_poisha(): void
    {
        $this->assertSame([34, 33, 33], array_values(Split::by(100, [1, 1, 1])));
        for ($i = 0; $i < 200; $i++) {
            $weights = array_map(fn () => random_int(0, 100000), range(1, random_int(1, 9)));
            $amount = random_int(0, 1000000);
            $this->assertSame(array_sum($weights) ? $amount : 0, array_sum(Split::by($amount, $weights)));
        }
    }

    public function test_a_phone_number_is_one_customer(): void
    {
        $salon = $this->salon();
        [$desk, $a, $service] = [$this->member($salon, 'reception'), $this->member($salon), $this->service($salon)];
        foreach (['01712-345678', '+8801712345678', '০১৭১২৩৪৫৬৭৮'] as $n => $phone) {
            $this->book($desk, [['service_id' => $service->id, 'member_id' => $a->id]], '2026-12-24T1'.(4 + $n).':00', ['phone' => $phone])->assertCreated();
        }
        $this->assertSame(1, Customer::withoutGlobalScopes()->count());
        $this->book($desk, [['service_id' => $service->id]], '2026-12-24T18:00', ['phone' => '12345'])->assertStatus(422)->assertJsonPath('error.code', 'PHONE');
    }
}
