<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Bill;
use App\Models\CommissionLine;
use App\Models\Device;
use App\Models\Login;
use App\Models\Member;
use App\Models\Salon;
use App\Support\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class StaffTest extends TestCase
{
    use RefreshDatabase;

    private const MONTH = '2026-12';

    private function rate(Member $by, int $percent, array $more = [], string $from = '2026-12-01'): void
    {
        $this->by($by, 'POST', 'pay/rates', $more + ['kind' => 'service', 'percent' => $percent, 'starts_on' => $from])->assertCreated();
    }

    private function earned(Salon $salon, Member $member): int
    {
        return (int) Tenant::for($salon, fn () => CommissionLine::where('member_id', $member->id)->sum('amount'));
    }

    private function cash(int $amount, array $more = []): array
    {
        return $more + ['uuid' => (string) Str::uuid(), 'method' => 'cash', 'amount' => $amount];
    }

    private function balanced(): void
    {
        $this->assertSame(0, (int) DB::table('ledger')->sum('amount'));
    }

    private function account(string $name): int
    {
        return (int) DB::table('ledger')->where('account', $name)->sum('amount');
    }

    /** Acceptance test 1. */
    public function test_commission_after_the_discount_is_shared_70_to_30(): void
    {
        $salon = $this->salon();
        [$owner, $a, $b, $service] = [$this->member($salon, 'owner'), $this->member($salon), $this->member($salon), $this->service($salon, ['price' => 200000])];
        $this->rate($owner, 2000);
        $items = [['service_id' => $service->id, 'staff' => [['member_id' => $a->id, 'share' => 7000], ['member_id' => $b->id, 'share' => 3000]]]];
        $bill = $this->sell($owner, $items, [['method' => 'cash', 'amount' => 180000]], ['discount' => 20000])->assertCreated()->json('bill');
        $this->assertSame([25200, 10800], [$this->earned($salon, $a), $this->earned($salon, $b)]);

        // Half of it is given back, then the bill is void: nothing is left, and no row was changed.
        $this->by($owner, 'POST', "bills/{$bill['id']}/refund", ['uuid' => (string) Str::uuid(), 'method' => 'cash', 'reason' => 'test', 'lines' => [['bill_item_id' => $bill['items'][0]['id'], 'amount' => 90000]]])->assertOk();
        $this->assertSame([12600, 5400], [$this->earned($salon, $a), $this->earned($salon, $b)]);
        $this->by($owner, 'POST', "bills/{$bill['id']}/void", ['reason' => 'test'])->assertOk();
        $this->assertSame([0, 0], [$this->earned($salon, $a), $this->earned($salon, $b)]);
        $this->assertSame(6, DB::table('commission_lines')->count());
        $this->expectException(QueryException::class);
        DB::table('commission_lines')->update(['amount' => 1]);
    }

    public function test_the_setting_decides_whether_the_discount_lowers_the_commission(): void
    {
        $salon = $this->salon();
        [$owner, $a, $service] = [$this->member($salon, 'owner'), $this->member($salon), $this->service($salon, ['price' => 200000])];
        $this->rate($owner, 2000);
        $this->by($owner, 'PUT', 'settings', ['commission_on' => 'gross'])->assertOk();
        $sell = fn (array $line, int $paid, array $more = []) => $this->sell($owner, [$line + ['service_id' => $service->id, 'staff' => [['member_id' => $a->id]]]], [['method' => 'cash', 'amount' => $paid]], $more)->assertCreated();
        $sell([], 180000, ['discount' => 20000]);
        $this->assertSame(40000, $this->earned($salon, $a));
        // Typing a lower price is a discount as well.
        $sell(['unit_price' => 150000], 150000);
        $this->assertSame(80000, $this->earned($salon, $a));
        // A later choice does not touch what was billed before it, not even when a rate is put right.
        $this->by($owner, 'PUT', 'settings', ['commission_on' => 'net'])->assertOk();
        $this->rate($owner, 1000);
        $this->assertSame(40000, $this->earned($salon, $a));
    }

    public function test_the_nearest_rate_of_the_day_counts(): void
    {
        $salon = $this->salon();
        [$owner, $a, $b] = [$this->member($salon, 'owner'), $this->member($salon), $this->member($salon)];
        [$one, $two, $serum] = [$this->service($salon, ['price' => 100000]), $this->service($salon, ['price' => 100000]), $this->product($salon, 50000)];
        $this->rate($owner, 1000);
        $this->rate($owner, 1500, ['service_category_id' => $one->service_category_id]);
        $this->rate($owner, 2000, ['member_id' => $a->id]);
        $this->rate($owner, 2500, ['member_id' => $a->id, 'service_id' => $two->id]);
        $this->rate($owner, 3000, ['member_id' => $a->id], '2026-12-25');
        $this->by($owner, 'POST', 'pay/rates', ['kind' => 'product', 'flat' => 5000, 'starts_on' => '2026-12-01'])->assertCreated();
        $sell = fn (Member $who, array $line) => $this->sell($owner, [$line + ['staff' => [['member_id' => $who->id]]]], [['method' => 'cash', 'amount' => 100000]])->assertCreated();
        $sell($a, ['service_id' => $one->id]);                      // their own 20%
        $sell($a, ['service_id' => $two->id]);                      // their own for this service, 25%
        $sell($b, ['service_id' => $one->id]);                      // the category, 15%
        $sell($b, ['product_id' => $serum->id, 'qty' => 2]);        // twice ৳50
        $this->assertSame([45000, 25000], [$this->earned($salon, $a), $this->earned($salon, $b)]);

        // Tomorrow the new rate counts, and today keeps the old one.
        Carbon::setTestNow('2026-12-25 12:00:00');
        $sell($a, ['service_id' => $one->id]);
        $this->assertSame(75000, $this->earned($salon, $a));
        // Taking the own rate away brings back the one for everybody.
        $this->by($owner, 'POST', 'pay/rates', ['kind' => 'service', 'member_id' => $a->id, 'starts_on' => '2026-12-25'])->assertCreated()->assertJsonPath('changed', 1);
        $this->assertSame(60000, $this->earned($salon, $a));
        $this->by($owner, 'POST', 'pay/rates', ['kind' => 'service', 'percent' => 1000, 'starts_on' => '2026-10-31'])->assertStatus(422);
    }

    /** Acceptance test 5. */
    public function test_salary_commission_and_tips_less_the_advance(): void
    {
        $salon = $this->salon();
        [$owner, $a, $service] = [$this->member($salon, 'owner'), $this->member($salon), $this->service($salon, ['price' => 2250000])];
        $this->rate($owner, 2000);
        $this->by($owner, 'POST', "pay/{$a->id}/terms", ['starts_on' => '2026-01-01', 'salary' => 1200000, 'overtime' => 0, 'board' => 0, 'cut_absent' => true])->assertCreated();
        $this->sell($owner, [['service_id' => $service->id, 'staff' => [['member_id' => $a->id]]]], [['method' => 'cash', 'amount' => 2330000]], ['tips' => [['member_id' => $a->id, 'amount' => 80000]]])->assertCreated();
        $this->by($owner, 'POST', "pay/{$a->id}/advance", $this->cash(200000))->assertCreated()->assertJsonPath('owed', 200000);

        $figure = $this->by($owner, 'GET', "pay/{$a->id}?month=".self::MONTH)->assertOk()->json('figure');
        $this->assertSame([1200000, 450000, 80000, 200000, 1530000], [$figure['salary'], $figure['commission'], $figure['tips'], $figure['advance'], $figure['net']]);
        $uuid = (string) Str::uuid();
        $slip = $this->by($owner, 'POST', "pay/{$a->id}/slip", ['uuid' => $uuid, 'month' => self::MONTH])->assertCreated()->assertJsonPath('slip.net', 1530000)->json('slip.id');
        $this->by($owner, 'POST', "pay/{$a->id}/slip", ['uuid' => $uuid, 'month' => self::MONTH])->assertCreated()->assertJsonPath('slip.id', $slip);
        $this->by($owner, 'POST', "pay/{$a->id}/slip", ['uuid' => (string) Str::uuid(), 'month' => self::MONTH])->assertStatus(409);
        $this->assertSame([1650000, 0, 0, -1530000], [$this->account('wages'), $this->account('tips_payable'), $this->account('staff_advances'), $this->account('wages_payable')]);

        $this->by($owner, 'POST', "pay/slips/$slip/pay", $this->cash(1530001))->assertStatus(422);
        $this->by($owner, 'POST', "pay/slips/$slip/pay", $this->cash(1000000))->assertOk()->assertJsonPath('slip.due', 530000);
        $this->by($owner, 'POST', "pay/slips/$slip/pay", $this->cash(530000, ['method' => 'bkash']))->assertOk()->assertJsonPath('slip.due', 0);
        $this->assertSame([0, 2330000 - 200000 - 1000000], [$this->account('wages_payable'), $this->account('cash')]);
        $this->balanced();

        // A refund after the slip comes off the next month, once.
        $bill = Tenant::for($salon, fn () => Bill::with('items')->first());
        $this->by($owner, 'POST', "bills/{$bill->id}/refund", ['uuid' => (string) Str::uuid(), 'method' => 'cash', 'reason' => 'test', 'lines' => [['bill_item_id' => $bill->items[0]->id, 'amount' => 225000]]])->assertOk();
        Carbon::setTestNow('2027-01-20 20:00:00');
        $this->by($owner, 'GET', "pay/{$a->id}?month=2027-01")->assertJsonPath('figure.commission', -45000)->assertJsonPath('figure.tips', 0)->assertJsonPath('figure.advance', 0)->assertJsonPath('figure.net', 1155000);
        // A slip that was paid cannot be made void before the money is taken back.
        $this->by($owner, 'POST', "pay/slips/$slip/void", ['reason' => 'test'])->assertStatus(409);
        foreach (DB::table('staff_payments')->where('kind', 'salary')->pluck('id') as $id) {
            $this->by($owner, 'POST', "pay/payments/$id/undo", ['reason' => 'test'])->assertOk();
            $this->by($owner, 'POST', "pay/payments/$id/undo", ['reason' => 'test'])->assertStatus(409);
        }
        $this->by($owner, 'POST', "pay/slips/$slip/void", ['reason' => 'test'])->assertOk();
        $this->by($owner, 'GET', "pay/{$a->id}?month=".self::MONTH)->assertJsonPath('slip', null)->assertJsonPath('owed', 200000)->assertJsonPath('tips', 80000);
        $this->assertSame([0, 0, 200000], [$this->account('wages'), $this->account('wages_payable'), $this->account('staff_advances')]);
        $this->balanced();
    }

    public function test_days_away_overtime_board_and_bonus(): void
    {
        $salon = $this->salon();
        [$owner, $a] = [$this->member($salon, 'owner'), $this->member($salon)];
        // ৳9,000 until the 15th, ৳12,000 from the 16th on; ৳60 an hour of overtime, ৳1,550 a month for the room.
        $this->by($owner, 'POST', "pay/{$a->id}/terms", ['starts_on' => '2026-06-01', 'salary' => 900000, 'overtime' => 6000, 'board' => -155000, 'cut_absent' => true])->assertCreated();
        $this->by($owner, 'POST', "pay/{$a->id}/terms", ['starts_on' => '2026-12-16', 'salary' => 1200000, 'overtime' => 6000, 'board' => -155000, 'cut_absent' => true])->assertCreated();
        $mark = fn (string $day, array $data) => $this->by($owner, 'PUT', "duty/{$a->id}", $data + ['day' => $day])->assertOk();
        $mark('2026-12-02', ['status' => 'absent']);
        $mark('2026-12-03', ['status' => 'half']);
        $mark('2026-12-20', ['status' => 'present', 'in' => '09:50', 'out' => '22:30', 'overtime_min' => 90]);
        $mark('2026-12-21', ['status' => 'present', 'in' => '10:20', 'out' => '22:00']);
        $this->by($owner, 'POST', 'duty/leaves', ['member_id' => $a->id, 'from_day' => '2026-12-22', 'to_day' => '2026-12-23', 'kind' => 'sick', 'is_paid' => false])->assertCreated();
        $this->by($owner, 'POST', 'duty/leaves', ['member_id' => $a->id, 'from_day' => '2026-12-23', 'to_day' => '2026-12-26', 'kind' => 'sick', 'is_paid' => true])->assertStatus(409);
        $this->by($owner, 'POST', 'pay/bonus', ['uuid' => $uuid = (string) Str::uuid(), 'month' => self::MONTH, 'reason' => 'ঈদ বোনাস', 'percent' => 5000, 'member_ids' => [$a->id]])->assertCreated()->assertJsonPath('given', 1);
        $this->by($owner, 'POST', 'pay/bonus', ['uuid' => $uuid, 'month' => self::MONTH, 'reason' => 'ঈদ বোনাস', 'percent' => 5000, 'member_ids' => [$a->id]])->assertCreated()->assertJsonPath('given', 0);
        $this->by($owner, 'POST', "pay/{$a->id}/entries", ['uuid' => (string) Str::uuid(), 'kind' => 'cut', 'month' => self::MONTH, 'amount' => 10000, 'reason' => 'ভাঙা ড্রায়ার'])->assertCreated();
        $entry = DB::table('pay_entries')->where('kind', 'cut')->value('id');

        $f = $this->by($owner, 'GET', "pay/{$a->id}?month=".self::MONTH)->json('figure');
        $this->assertSame(intdiv(900000 * 15 + 1200000 * 16 + 15, 31), $f['salary']);
        $this->assertSame(45000 + 80000, $f['absent']);             // a day and a half of ৳300, two days of ৳400
        $this->assertSame([9000, -155000, 600000, 10000], [$f['overtime'], $f['board'], $f['bonus'], $f['cut']]);
        $this->assertSame([1, 1, 2, 1, 2], [$f['facts']['absent'], $f['facts']['half'], $f['facts']['worked'], $f['facts']['undecided'], $f['facts']['unpaid']]);
        $this->assertSame($f['salary'] - $f['absent'] + 9000 - 155000 + 600000 - 10000, $f['net']);
        $this->by($owner, 'POST', "pay/entries/$entry/undo")->assertOk();
        $this->by($owner, 'POST', "pay/entries/$entry/undo")->assertStatus(409);
        $this->by($owner, 'GET', "pay/{$a->id}?month=".self::MONTH)->assertJsonPath('figure.cut', 0);
    }

    public function test_more_taken_off_than_earned_becomes_an_advance(): void
    {
        $salon = $this->salon();
        [$owner, $a] = [$this->member($salon, 'owner'), $this->member($salon)];
        $this->by($owner, 'POST', "pay/{$a->id}/slip", ['uuid' => (string) Str::uuid(), 'month' => self::MONTH])->assertStatus(422);
        $this->by($owner, 'POST', "pay/{$a->id}/entries", ['uuid' => (string) Str::uuid(), 'kind' => 'cut', 'month' => self::MONTH, 'amount' => 50000, 'reason' => 'ক্ষতি'])->assertCreated();
        $this->by($owner, 'POST', "pay/{$a->id}/slip", ['uuid' => (string) Str::uuid(), 'month' => self::MONTH])->assertCreated()->assertJsonPath('slip.net', 0)->assertJsonPath('slip.carried', 50000);
        $this->by($owner, 'GET', "pay/{$a->id}?month=2027-01")->assertJsonPath('owed', 50000);
        $this->by($owner, 'POST', "pay/{$a->id}/advance", $this->cash(60000, ['back' => true]))->assertStatus(422);
        $this->by($owner, 'POST', "pay/{$a->id}/advance", $this->cash(50000, ['back' => true]))->assertCreated()->assertJsonPath('owed', 0);
        $this->balanced();
    }

    public function test_targets_pay_by_steps(): void
    {
        $salon = $this->salon();
        [$owner, $a, $b, $service] = [$this->member($salon, 'owner'), $this->member($salon), $this->member($salon), $this->service($salon, ['price' => 7000000])];
        $slabs = [['from' => 5000000, 'percent' => 500], ['from' => 3000000, 'percent' => 200]];
        $this->by($owner, 'POST', 'pay/targets', ['month' => self::MONTH, 'whole' => false, 'slabs' => $slabs])->assertCreated();
        $this->by($owner, 'POST', 'pay/targets', ['month' => self::MONTH, 'whole' => true, 'slabs' => $slabs, 'member_id' => $b->id])->assertCreated();
        foreach ([$a, $b] as $who) {
            $this->sell($owner, [['service_id' => $service->id, 'staff' => [['member_id' => $who->id]]]], [['method' => 'cash', 'amount' => 7000000]])->assertCreated();
        }
        // 2% of what lies between 30,000 and 50,000 and 5% above it; for the other one 5% of everything.
        $this->by($owner, 'GET', "pay/{$a->id}?month=".self::MONTH)->assertJsonPath('figure.target', 40000 + 100000);
        $this->by($owner, 'GET', "pay/{$b->id}?month=".self::MONTH)->assertJsonPath('figure.target', 350000);
        $this->by($owner, 'POST', 'pay/targets', ['month' => '2026-11', 'whole' => false, 'slabs' => $slabs])->assertStatus(422);
        $text = $this->by($a, 'GET', 'my/pay')->assertOk()->assertJsonPath('target.amount', 140000)->getContent();
        $this->assertStringNotContainsString('7000000', $text);
    }

    public function test_tips_can_be_handed_over_before_the_slip(): void
    {
        $salon = $this->salon();
        [$owner, $a, $service] = [$this->member($salon, 'owner'), $this->member($salon), $this->service($salon)];
        $bill = $this->sell($owner, [['service_id' => $service->id, 'staff' => [['member_id' => $a->id]]]], [['method' => 'cash', 'amount' => 60000]], ['tips' => [['member_id' => $a->id, 'amount' => 10000]]])->json('bill.id');
        $this->by($owner, 'POST', "pay/{$a->id}/tips", $this->cash(10001))->assertStatus(422);
        $this->by($owner, 'POST', "pay/{$a->id}/tips", $this->cash(10000))->assertCreated()->assertJsonPath('tips', 0);
        $this->assertSame(0, $this->account('tips_payable'));
        // The bill turns out wrong after the tip was handed over: it comes off the wages.
        $this->by($owner, 'POST', "bills/$bill/void", ['reason' => 'test'])->assertOk();
        $this->by($owner, 'GET', "pay/{$a->id}?month=".self::MONTH)->assertJsonPath('figure.tips', -10000);
        $this->balanced();
    }

    public function test_wages_are_closed_to_everybody_who_may_not_see_them(): void
    {
        $salon = $this->salon();
        [$owner, $manager, $desk, $a, $b] = [$this->member($salon, 'owner'), $this->member($salon, 'manager'), $this->member($salon, 'reception'), $this->member($salon), $this->member($salon)];
        $terms = ['starts_on' => '2026-01-01', 'salary' => 1234500, 'overtime' => 0, 'board' => 0, 'cut_absent' => true];
        $this->by($owner, 'POST', "pay/{$a->id}/terms", $terms)->assertCreated();
        foreach ([$manager, $desk, $a] as $who) {
            $this->by($who, 'GET', "pay/{$a->id}")->assertStatus(403);
            $this->by($who, 'GET', 'pay')->assertStatus(403);
        }
        $this->by($desk, 'GET', 'duty')->assertStatus(403);
        $this->by($owner, 'PUT', 'settings', ['manager_pay' => true])->assertOk();
        $this->by($manager, 'GET', "pay/{$a->id}")->assertOk();
        // Not their own, by whatever way.
        $this->by($manager, 'POST', "pay/{$manager->id}/terms", $terms)->assertStatus(403)->assertJsonPath('error.code', 'OWN_PAY');
        $this->by($manager, 'POST', 'pay/rates', ['kind' => 'service', 'percent' => 9000, 'member_id' => $manager->id, 'starts_on' => '2026-12-24'])->assertStatus(403);
        $this->by($manager, 'POST', 'pay/bonus', ['uuid' => (string) Str::uuid(), 'month' => self::MONTH, 'reason' => 'test', 'amount' => 100, 'member_ids' => [$manager->id]])->assertStatus(403);
        $this->by($manager, 'PUT', "duty/{$manager->id}", ['day' => '2026-12-24', 'status' => 'present'])->assertStatus(403);
        // Everybody sees their own, and nobody else's.
        $this->by($a, 'GET', 'my/pay')->assertOk()->assertJsonPath('salary', 1234500);
        $this->assertStringNotContainsString('1234500', $this->by($b, 'GET', 'my/pay')->assertOk()->getContent());

        $other = $this->member($this->salon(2), 'owner');
        foreach ([['GET', "pay/{$a->id}"], ['POST', "pay/{$a->id}/advance", $this->cash(100)], ['PUT', "duty/{$a->id}", ['day' => '2026-12-24', 'status' => 'present']]] as $call) {
            $this->by($other, ...$call)->assertStatus(404);
        }
        $this->by($other, 'POST', 'pay/bonus', ['uuid' => (string) Str::uuid(), 'month' => self::MONTH, 'reason' => 'test', 'amount' => 100, 'member_ids' => [$a->id]])->assertStatus(422);
    }

    public function test_attendance_is_given_at_the_counter(): void
    {
        $salon = $this->salon();
        [$owner, $a] = [$this->member($salon, 'owner'), $this->member($salon)];
        $this->by($a, 'POST', 'my/clock', ['kind' => 'in'])->assertStatus(403);
        $device = Tenant::for($salon, fn () => Device::create(['name' => 'Counter', 'token' => 'x']));
        Login::withoutGlobalScopes()->where('member_id', $a->id)->update(['device_id' => $device->id]);
        $this->by($a, 'POST', 'my/clock', ['kind' => 'out'])->assertStatus(422);
        Carbon::setTestNow('2026-12-24 10:25:00');
        $this->by($a, 'POST', 'my/clock', ['kind' => 'in'])->assertOk();
        Carbon::setTestNow('2026-12-24 11:00:00');
        $this->by($a, 'POST', 'my/clock', ['kind' => 'in'])->assertOk();
        $this->by($a, 'GET', 'my/day')->assertJsonPath('clock.in', '10:25')->assertJsonPath('clock.may', true);
        // After midnight, still the same working day.
        Carbon::setTestNow('2026-12-25 00:30:00');
        $this->by($a, 'POST', 'my/clock', ['kind' => 'out'])->assertOk();
        $row = collect($this->by($owner, 'GET', 'duty?day=2026-12-24')->json('rows'))->firstWhere('member_id', $a->id);
        $this->assertSame([25, 210, null], [$row['mark']['late'], $row['mark']['beyond'], $row['mark']['overtime_min']]);
        $this->assertSame(1, Tenant::for($salon, fn () => Attendance::count()));
        $this->by($owner, 'POST', 'duty/present', ['day' => '2026-12-24'])->assertOk()->assertJsonPath('marked', 0);
    }

    public function test_leave_and_shifts_change_who_can_be_booked(): void
    {
        $salon = $this->salon();
        [$owner, $a, $b, $service] = [$this->member($salon, 'owner'), $this->member($salon), $this->member($salon), $this->service($salon)];
        $this->book($owner, [['service_id' => $service->id, 'member_id' => $a->id]], '2026-12-26T12:00')->assertCreated();
        $leave = $this->by($a, 'POST', 'my/leaves', ['from_day' => '2026-12-26', 'to_day' => '2026-12-27', 'kind' => 'casual', 'reason' => 'বাড়ি যাব'])->assertCreated()->json('leave.id');
        $this->by($a, 'POST', 'my/leaves', ['from_day' => '2026-12-27', 'to_day' => '2026-12-28', 'kind' => 'casual'])->assertStatus(409);
        $this->by($owner, 'GET', 'duty/leaves')->assertJsonPath('leaves.0.booked', 1);
        // Asking changes nothing yet.
        $this->book($owner, [['service_id' => $service->id, 'member_id' => $a->id]], '2026-12-26T14:00')->assertCreated();
        $this->by($b, 'DELETE', "my/leaves/$leave")->assertStatus(404);
        $this->by($owner, 'POST', "duty/leaves/$leave", ['status' => 'approved'])->assertOk()->assertJsonCount(2, 'booked');
        $this->by($a, 'DELETE', "my/leaves/$leave")->assertStatus(404);
        $this->book($owner, [['service_id' => $service->id, 'member_id' => $a->id]], '2026-12-26T16:00')->assertStatus(409)->assertJsonPath('error.code', 'ON_LEAVE');
        $this->book($owner, [['service_id' => $service->id]], '2026-12-26T16:00')->assertCreated()->assertJsonPath('booking.items.0.member_id', $b->id);
        $this->by($owner, 'GET', 'board?day=2026-12-26')->assertJsonPath("away.{$a->id}", 'leave');

        // A shift from 14 to 18, and a day off, on the page where customers choose.
        $shift = $this->by($owner, 'POST', 'duty/shifts', ['name' => 'বিকাল', 'from' => 840, 'to' => 1080, 'is_active' => true])->assertOk()->json('id');
        $this->by($owner, 'POST', 'duty/roster', ['member_ids' => [$a->id, $b->id], 'days' => ['2026-12-29'], 'what' => 'shift', 'shift_id' => $shift])->assertOk();
        $this->by($owner, 'POST', 'duty/roster', ['member_ids' => [$a->id, $b->id], 'days' => ['2026-12-30'], 'what' => 'off'])->assertOk();
        $times = fn (string $day) => $this->by($owner, 'GET', "times?day=$day&services[]={$service->id}")->assertOk()->json('times');
        $this->assertSame(['14:00', '17:30'], [substr($times('2026-12-29')[0], -5), substr(collect($times('2026-12-29'))->last(), -5)]);
        $this->assertSame([], $times('2026-12-30'));
        $this->by($owner, 'POST', 'duty/roster', ['member_ids' => [$a->id], 'days' => ['2026-12-30'], 'what' => 'usual'])->assertOk();
        $this->assertNotSame([], $times('2026-12-30'));
        $this->by($a, 'GET', 'my/leaves')->assertOk()->assertJsonPath('days.5.hours.from', 840)->assertJsonPath('days.2.leave', true);
    }

    public function test_customers_rate_the_work_once(): void
    {
        $salon = $this->salon();
        [$owner, $a, $service, $customer] = [$this->member($salon, 'owner'), $this->member($salon), $this->service($salon), $this->customer($salon)];
        $bill = $this->sell($owner, [['service_id' => $service->id, 'staff' => [['member_id' => $a->id]]]], [['method' => 'cash', 'amount' => 50000]], ['customer_id' => $customer->id])->json('bill');
        $code = $this->by($owner, 'POST', "bills/{$bill['id']}/rating-link")->assertOk()->json('code');
        $page = $this->getJson("/api/public/r/$code")->assertOk()->assertJsonPath('items.0.staff.0', $a->name)->getContent();
        foreach (['50000', '1712345678', 'Karima', 'geckox'] as $secret) {
            $this->assertStringNotContainsStringIgnoringCase($secret, $page);
        }
        $this->postJson("/api/public/r/$code", ['stars' => [$bill['items'][0]['id'] => 6]], ['X-Salon' => '1'])->assertStatus(422);
        $this->postJson("/api/public/r/$code", ['stars' => [$bill['items'][0]['id'] + 99 => 5]], ['X-Salon' => '1'])->assertStatus(422);
        $this->postJson("/api/public/r/$code", ['stars' => [$bill['items'][0]['id'] => 2], 'comment' => 'রং একটু গাঢ় হয়েছে'], ['X-Salon' => '1'])->assertCreated();
        $this->postJson("/api/public/r/$code", ['stars' => [$bill['items'][0]['id'] => 5]], ['X-Salon' => '1'])->assertStatus(409);
        $this->by($owner, 'GET', 'quality')->assertOk()->assertJsonPath('people.0.stars', 2)->assertJsonPath('people.0.low', 1)->assertJsonPath('comments.0.comment', 'রং একটু গাঢ় হয়েছে');
        $this->by($a, 'GET', 'quality')->assertStatus(403);
        $this->getJson('/api/public/r/'.str_repeat('a', 20))->assertStatus(404);
        $second = $this->sell($owner, [['service_id' => $service->id, 'staff' => [['member_id' => $a->id]]]], [['method' => 'cash', 'amount' => 50000]])->json('bill');
        Login::withoutGlobalScopes()->update(['expires_at' => '2027-12-31 00:00:00']);
        Carbon::setTestNow('2027-02-20 12:00:00');
        $this->by($owner, 'POST', "bills/{$second['id']}/rating-link")->assertStatus(422);
    }

    public function test_work_done_again_and_customers_who_return(): void
    {
        $salon = $this->salon();
        [$owner, $a, $b, $service] = [$this->member($salon, 'owner'), $this->member($salon), $this->member($salon), $this->service($salon, ['price' => 100000])];
        [$one, $two] = [$this->customer($salon), $this->customer($salon, ['name' => 'Rina', 'phone' => '01812345678'])];
        $this->rate($owner, 2000);
        $sell = fn (Member $who, $customer) => $this->sell($owner, [['service_id' => $service->id, 'staff' => [['member_id' => $who->id]]]], [['method' => 'cash', 'amount' => 100000]], ['customer_id' => $customer->id])->assertCreated()->json('bill');
        $first = $sell($a, $one);
        $sell($a, $two);
        $redo = ['uuid' => (string) Str::uuid(), 'member_id' => $b->id, 'day' => '2026-12-24', 'reason' => 'রং সমান হয়নি', 'move' => true];
        $this->by($owner, 'POST', "bill-items/{$first['items'][0]['id']}/redo", $redo)->assertCreated();
        $this->by($owner, 'POST', "bill-items/{$first['items'][0]['id']}/redo", $redo)->assertCreated();
        $this->assertSame([20000, 20000], [$this->earned($salon, $a), $this->earned($salon, $b)]);
        Carbon::setTestNow('2027-01-05 12:00:00');
        $sell($b, $one);
        $people = collect($this->by($owner, 'GET', 'quality?from=2026-12-01&to=2026-12-31')->assertOk()->assertJsonCount(1, 'redos')->json('people'))->keyBy('member_id');
        $this->assertSame([2, 1, 2, 1, 0], [$people[$a->id]['works'], $people[$a->id]['redo'], $people[$a->id]['customers'], $people[$a->id]['back'], $people[$a->id]['same']]);
        // A rate put right later leaves alone what was moved by hand, and a void takes back from whoever has it.
        $this->rate($owner, 1000);
        $this->by($owner, 'POST', "bills/{$first['id']}/void", ['reason' => 'test'])->assertOk();
        $this->assertSame([10000, 10000], [$this->earned($salon, $a), $this->earned($salon, $b)]);
    }
}
