<?php

namespace App\Services;

use App\Exceptions\Refused;
use App\Models\HomeVisit;
use App\Models\Member;
use App\Models\VisitCheck;
use App\Support\Tenant;

/** Staff at the home of a customer: who is there, who is back, and what goes along. */
class Visits
{
    public function check(HomeVisit $visit, Member $member, string $kind): void
    {
        $booking = $visit->booking;
        if (! $booking->day->isToday() && ! $booking->day->isYesterday()) {
            throw new Refused('NOT_NOW', 'হাজিরা শুধু কাজের দিনে দেওয়া যায়।', 'Checking in is possible on the day of the work.');
        }
        if (! $booking->holds() || ! $booking->items()->where('member_id', $member->id)->exists()) {
            throw new Refused('NOT_FOUND', 'পাওয়া যায়নি।', 'Not found.', 404);
        }
        if ($kind === 'back' && ! $visit->checks()->where('member_id', $member->id)->where('kind', 'arrived')->exists()) {
            throw new Refused('NOT_THERE', 'আগে পৌঁছানোর হাজিরা দিন।', 'Check in as arrived first.');
        }
        VisitCheck::firstOrCreate(['home_visit_id' => $visit->id, 'member_id' => $member->id, 'kind' => $kind], ['at' => now(), 'noted_by' => Tenant::member()->id]);
    }

    /** @param array<int, bool> $ticks by the place in the list */
    public function kit(HomeVisit $visit, array $ticks): void
    {
        $visit->update(['kit' => array_map(fn (array $one, int $n): array => ['text' => $one['text'], 'done' => (bool) ($ticks[$n] ?? $one['done'])], $visit->kit, array_keys($visit->kit))]);
    }
}
