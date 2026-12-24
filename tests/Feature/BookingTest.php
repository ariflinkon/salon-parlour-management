<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Support\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class BookingTest extends TestCase
{
    use RefreshDatabase;

    /** Acceptance test 6, first half: two devices, the same person, the same time. */
    public function test_the_second_booking_of_the_same_person_at_the_same_time_is_refused(): void
    {
        $salon = $this->salon();
        [$owner, $desk, $ruma] = [$this->member($salon, 'owner'), $this->member($salon, 'reception'), $this->member($salon)];
        [$service, $chairs] = [$this->service($salon), $this->chairs($salon)];
        $item = fn (int $chair): array => [['service_id' => $service->id, 'member_id' => $ruma->id, 'place_id' => $chairs[$chair]]];
        $this->book($owner, $item(0))->assertCreated();
        foreach (['2026-12-24T14:00', '2026-12-24T14:25', '2026-12-24T13:35'] as $start) {
            $this->book($desk, $item(1), $start)->assertStatus(409)->assertJsonPath('error.code', 'BUSY');
        }
        // Right after it is fine, and nothing of the refused ones is left.
        $this->book($desk, $item(1), '2026-12-24T14:30')->assertCreated();
        $this->assertSame(2, Booking::withoutGlobalScopes()->count());
        $this->assertSame(2, DB::table('booking_items')->count());
    }

    /** Acceptance test 6, second half: while the colour sets, the same person works at another chair. */
    public function test_somebody_whose_client_waits_for_the_colour_can_serve_another_chair(): void
    {
        $salon = $this->salon();
        [$owner, $ruma, $chairs] = [$this->member($salon, 'owner'), $this->member($salon), $this->chairs($salon)];
        $colour = $this->service($salon, ['work_min' => 30, 'wait_min' => 40, 'finish_min' => 30]);
        $cut = $this->service($salon, ['work_min' => 40]);
        $this->book($owner, [['service_id' => $colour->id, 'member_id' => $ruma->id, 'place_id' => $chairs[0]]])->assertCreated();   // busy 14:00-14:30 and 15:10-15:40
        $at = fn (string $start, int $chair) => $this->book($owner, [['service_id' => $cut->id, 'member_id' => $ruma->id, 'place_id' => $chairs[$chair]]], $start);
        $at('2026-12-24T14:30', 0)->assertStatus(409);                 // the client still sits there
        $at('2026-12-24T14:35', 1)->assertStatus(409);                 // would run into the washing
        $at('2026-12-24T14:30', 1)->assertCreated();
    }

    public function test_the_database_itself_refuses_a_double_booking(): void
    {
        $salon = $this->salon();
        $row = ['kind' => 'm', 'target_id' => 5, 'slot' => 5900000, 'salon_id' => $salon->id];
        DB::table('busy_slots')->insert($row);
        $this->expectException(QueryException::class);
        DB::table('busy_slots')->insert($row);
    }

    public function test_a_chair_or_room_is_not_given_twice(): void
    {
        $salon = $this->salon();
        [$owner, $a, $b] = [$this->member($salon, 'owner'), $this->member($salon), $this->member($salon)];
        $facial = $this->service($salon, ['place' => 'room']);                                                                      // there is one room
        $this->book($owner, [['service_id' => $facial->id, 'member_id' => $a->id]])->assertCreated();
        $this->book($owner, [['service_id' => $facial->id, 'member_id' => $b->id]])->assertStatus(409);
    }

    public function test_dragging_moves_one_service_and_an_old_view_is_told(): void
    {
        $salon = $this->salon();
        [$owner, $a, $b] = [$this->member($salon, 'owner'), $this->member($salon), $this->member($salon)];
        $service = $this->service($salon);
        $first = $this->book($owner, [['service_id' => $service->id, 'member_id' => $a->id]])->json('booking');
        $this->book($owner, [['service_id' => $service->id, 'member_id' => $b->id]], '2026-12-24T16:00')->assertCreated();
        $move = fn (string $start, int $member, int $version) => $this->by($owner, 'POST', "booking-items/{$first['items'][0]['id']}/move", ['start' => $start, 'member_id' => $member, 'version' => $version]);
        $move('2026-12-24T16:10', $b->id, 1)->assertStatus(409)->assertJsonPath('error.code', 'BUSY');
        $move('2026-12-24T17:00', $b->id, 1)->assertOk()->assertJsonPath('booking.starts_at', '2026-12-24T17:00')->assertJsonPath('booking.version', 2);
        $move('2026-12-24T18:00', $b->id, 1)->assertStatus(409)->assertJsonPath('error.code', 'CHANGED');
        // The old time is free again.
        $this->book($owner, [['service_id' => $service->id, 'member_id' => $a->id]])->assertCreated();
    }

    public function test_a_dragged_booking_takes_another_free_chair_when_its_own_is_taken(): void
    {
        $salon = $this->salon();
        [$owner, $a, $b] = [$this->member($salon, 'owner'), $this->member($salon), $this->member($salon)];
        [$one, $two] = $this->chairs($salon);
        $service = $this->service($salon, ['place' => 'chair']);
        $item = fn ($member, $place) => [['service_id' => $service->id, 'member_id' => $member->id, 'place_id' => $place]];
        $first = $this->book($owner, $item($a, $one))->assertCreated()->json('booking');
        $this->book($owner, $item($b, $one), '2026-12-24T17:00')->assertCreated();
        $move = fn (array $to) => $this->by($owner, 'POST', "booking-items/{$first['items'][0]['id']}/move", ['start' => '2026-12-24T17:00'] + $to);
        $move(['place_id' => $one])->assertStatus(409);
        $move(['member_id' => $a->id])->assertOk()->assertJsonPath('booking.items.0.place_id', $two);
        $move(['member_id' => $b->id])->assertStatus(409);
    }

    public function test_cancelling_frees_the_time_and_bringing_it_back_needs_it_free(): void
    {
        $salon = $this->salon();
        [$owner, $a, $service] = [$this->member($salon, 'owner'), $this->member($salon), $this->service($salon)];
        $items = [['service_id' => $service->id, 'member_id' => $a->id]];
        $first = $this->book($owner, $items)->json('booking.id');
        $this->by($owner, 'POST', "bookings/$first/status", ['status' => 'cancelled', 'reason' => 'অসুস্থ'])->assertOk();
        $this->book($owner, $items)->assertCreated();
        $this->by($owner, 'POST', "bookings/$first/status", ['status' => 'confirmed'])->assertStatus(409);
        $this->by($owner, 'GET', "bookings/$first")->assertJsonPath('booking.status', 'cancelled')->assertJsonPath('booking.cancel_reason', 'অসুস্থ');
    }

    public function test_the_first_free_person_who_can_do_it_is_chosen(): void
    {
        $salon = $this->salon();
        $owner = $this->member($salon, 'owner');
        [$man, $woman] = [$this->member($salon, 'staff', ['gender' => 'male']), $this->member($salon, 'staff', ['gender' => 'female'])];
        [$cut, $nails] = [$this->service($salon), $this->service($salon)];
        Tenant::for($salon, fn () => $man->services()->sync([$cut->id]));
        $this->book($owner, [['service_id' => $cut->id]], more: ['want_gender' => 'female'])->assertCreated()->assertJsonPath('booking.items.0.member_id', $woman->id);
        $this->book($owner, [['service_id' => $cut->id]])->assertCreated()->assertJsonPath('booking.items.0.member_id', $man->id);
        $this->book($owner, [['service_id' => $nails->id, 'member_id' => $man->id]], '2026-12-24T17:00')->assertStatus(422)->assertJsonPath('error.code', 'CANNOT_DO');
    }

    public function test_price_follows_hair_length_and_level(): void
    {
        $salon = $this->salon();
        [$owner, $expert] = [$this->member($salon, 'owner'), $this->member($salon, 'staff', ['level' => 'expert'])];
        $service = $this->service($salon, ['price_by' => 'both', 'price' => 50000]);
        Tenant::for($salon, fn () => $service->prices()->createMany([['length' => 'long', 'level' => 'expert', 'price' => 90000], ['length' => 'long', 'level' => 'senior', 'price' => 70000]]));
        $this->book($owner, [['service_id' => $service->id, 'member_id' => $expert->id, 'length' => 'long']])->assertJsonPath('booking.items.0.price', 90000);
        $this->book($owner, [['service_id' => $service->id, 'member_id' => $expert->id, 'length' => 'short']], '2026-12-24T16:00')->assertJsonPath('booking.items.0.price', 50000);
    }

    public function test_repeated_bookings_leave_out_what_is_taken(): void
    {
        $salon = $this->salon();
        [$owner, $a, $service] = [$this->member($salon, 'owner'), $this->member($salon), $this->service($salon)];
        $items = [['service_id' => $service->id, 'member_id' => $a->id]];
        $this->book($owner, $items, '2027-01-07T14:00')->assertCreated();
        $this->book($owner, $items, more: ['repeat' => ['unit' => 'week', 'every' => 1, 'times' => 4]])->assertCreated()->assertJsonPath('made', 3)->assertJsonPath('left_out', ['2027-01-07']);
    }

    public function test_a_break_takes_the_time_and_sending_twice_books_once(): void
    {
        $salon = $this->salon();
        [$owner, $a, $service] = [$this->member($salon, 'owner'), $this->member($salon), $this->service($salon)];
        $block = $this->by($owner, 'POST', 'blocks', ['member_id' => $a->id, 'starts_at' => '2026-12-24T14:00', 'ends_at' => '2026-12-24T15:00', 'reason' => 'বিরতি'])->assertCreated()->json('id');
        $items = [['service_id' => $service->id, 'member_id' => $a->id]];
        $this->book($owner, $items)->assertStatus(409);
        $this->by($owner, 'DELETE', "blocks/$block")->assertOk();
        $uuid = (string) Str::uuid();
        $one = $this->book($owner, $items, more: ['uuid' => $uuid])->assertCreated()->json('booking.id');
        $this->book($owner, $items, more: ['uuid' => $uuid])->assertSuccessful()->assertJsonPath('booking.id', $one);
    }

    public function test_free_times_know_the_hours_the_closed_days_and_the_bookings(): void
    {
        $salon = $this->salon();
        [$owner, $a, $service] = [$this->member($salon, 'owner'), $this->member($salon), $this->service($salon, ['work_min' => 60])];
        $times = fn (string $day) => $this->by($owner, 'GET', "times?day=$day&services[]={$service->id}")->assertOk()->json('times');
        $this->assertSame(['10:00', '20:00'], [$times('2026-12-25')[0], last($times('2026-12-25'))]);
        $this->assertSame('12:00', $times('2026-12-24')[0]);
        $this->book($owner, [['service_id' => $service->id, 'member_id' => $a->id]], '2026-12-25T11:00');
        $this->assertNotContains('10:15', $times('2026-12-25'));
        $this->assertContains('12:00', $times('2026-12-25'));
        $this->by($owner, 'PUT', 'settings/hours', ['hours' => array_fill(0, 7, ['from' => 600, 'to' => 1260]), 'closed_dates' => ['2026-12-25']])->assertOk();
        $this->assertSame([], $times('2026-12-25'));
    }

    public function test_walk_ins_get_numbers_a_wait_and_a_chair(): void
    {
        $salon = $this->salon();
        [$desk, $a, $service] = [$this->member($salon, 'reception'), $this->member($salon), $this->service($salon)];
        $add = fn (string $name) => $this->by($desk, 'POST', 'tokens', ['uuid' => (string) Str::uuid(), 'name' => $name, 'services' => [['id' => $service->id]]])->assertCreated()->json('token');
        [$one, $two] = [$add('Rina'), $add('Mina')];
        $this->assertSame([1, 2], [$one['number'], $two['number']]);
        $list = $this->by($desk, 'GET', 'tokens')->json('tokens');
        $this->assertSame([0, 30], array_column($list, 'wait'));
        $this->by($desk, 'POST', "tokens/{$one['id']}/start", ['member_id' => $a->id])->assertOk()->assertJsonPath('token.status', 'serving');
        $this->by($desk, 'POST', "tokens/{$two['id']}/start", ['member_id' => $a->id])->assertStatus(409);
        $this->by($desk, 'POST', "tokens/{$one['id']}/start")->assertStatus(409)->assertJsonPath('error.code', 'NOT_WAITING');
        // The TV shows numbers, and no names.
        $tv = $this->getJson('/api/public/tv/'.$salon->tv_key)->assertOk()->assertJsonPath('serving.0.number', 1)->assertJsonPath('waiting.0.number', 2);
        $this->assertStringNotContainsString('Rina', $tv->getContent());
        $this->assertStringNotContainsString('Mina', $tv->getContent());
    }

    public function test_waitlist_says_when_a_time_is_free(): void
    {
        $salon = $this->salon();
        [$desk, $a, $service] = [$this->member($salon, 'reception'), $this->member($salon), $this->service($salon, ['work_min' => 60])];
        $booking = $this->book($desk, [['service_id' => $service->id, 'member_id' => $a->id]], '2026-12-25T16:00')->json('booking.id');
        $this->by($desk, 'POST', 'waitlist', ['name' => 'Salma', 'phone' => '01812345678', 'services' => [$service->id], 'day' => '2026-12-25', 'from_min' => 960, 'to_min' => 1000])->assertCreated();
        $this->by($desk, 'GET', 'waitlist')->assertJsonPath('rows.0.free', []);
        $this->by($desk, 'POST', "bookings/$booking/status", ['status' => 'cancelled']);
        $this->by($desk, 'GET', 'waitlist')->assertJsonPath('rows.0.free.0', '16:00');
    }
}
