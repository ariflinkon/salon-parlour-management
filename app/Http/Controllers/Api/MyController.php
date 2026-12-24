<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\Refused;
use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\BookingItem;
use App\Models\BridalCheck;
use App\Models\HomeVisit;
use App\Services\Bookings;
use App\Services\Visits;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** What a member of staff sees: their own work, with the first name of the customer and no number, no price, no list. */
class MyController extends Controller
{
    public function day(Request $request): JsonResponse
    {
        $day = Carbon::parse($request->validate(['day' => 'nullable|date_format:Y-m-d'])['day'] ?? 'today');
        $rows = BookingItem::with('booking.customer', 'booking.visit.area', 'booking.visit.checks', 'booking.event.file.photos', 'booking.items.member', 'place', 'bridal')->where('member_id', Tenant::member()->id)->whereDate('starts_at', $day)
            ->whereHas('booking', fn ($q) => $q->whereIn('status', Booking::HOLDS))->orderBy('starts_at')->get();

        $jobs = BridalCheck::with('file.events')->where('member_id', Tenant::member()->id)->whereNull('done_at')->whereHas('file', fn ($q) => $q->where('status', 'booked'))->get();

        return response()->json(['day' => $day->format('Y-m-d'), 'help' => Tenant::salon()->setting('home_contact'),
            'jobs' => $jobs->map(fn (BridalCheck $c): array => ['id' => $c->id, 'text' => $c->text, 'day' => $c->file->events->first(fn ($e) => $e->starts_at->gte(today()))?->starts_at->format('Y-m-d')])->all(), 'items' => $rows->map(fn (BookingItem $i): array => [
                'id' => $i->id, 'booking_id' => $i->booking_id, 'service' => $i->name, 'length' => $i->length, 'place' => $i->place?->name, 'starts_at' => $i->starts_at->format('Y-m-d\TH:i'), 'ends_at' => $i->endsAt()->format('Y-m-d\TH:i'),
                'work_min' => $i->work_min, 'wait_min' => $i->wait_min, 'finish_min' => $i->finish_min, 'status' => $i->booking->status, 'version' => $i->booking->version, 'note' => self::withoutNumbers($i->booking->note), 'customer' => self::shortName($i->booking->customer?->name),
                'for_whom' => self::withoutNumbers($i->bridal?->for_whom), 'event' => $i->booking->event ? ['kind' => $i->booking->event->kind, 'ready_at' => $i->booking->event->ready_at?->format('Y-m-d\TH:i'), 'photos' => $i->booking->event->file->photos->where('kind', 'idea')->pluck('uuid')->values()] : null,
                'visit' => $this->visit($i->booking),
            ])->all()]);
    }

    /** Where to go. The address is told from the day before to the day after, not months ahead and not for ever. @return array<string, mixed>|null */
    private function visit(Booking $booking): ?array
    {
        if ($booking->visit === null) {
            return null;
        }
        $near = abs((int) today()->diffInDays($booking->day)) <= 1;

        return ['id' => $booking->visit->id, 'area' => $booking->visit->area?->name, 'address' => $near ? self::withoutNumbers($booking->visit->address) : null, 'travel_min' => $booking->visit->travel_min, 'kit' => $booking->visit->kit,
            'team' => $booking->items->pluck('member.name')->filter()->unique()->values()] + collect(['arrived', 'back'])->mapWithKeys(fn (string $kind): array => [$kind => $booking->visit->checks->where('member_id', Tenant::member()->id)->firstWhere('kind', $kind)?->at->format('H:i')])->all();
    }

    /** "I am there", "I am back", and the ticks of what goes along. */
    public function check(Request $request, HomeVisit $visit, Visits $visits): JsonResponse
    {
        $data = $request->validate(['kind' => 'required|in:arrived,back,kit', 'kit' => 'required_if:kind,kit|array', 'kit.*' => 'boolean']);
        if (! $visit->booking->items()->where('member_id', Tenant::member()->id)->exists()) {
            throw new Refused('NOT_FOUND', 'পাওয়া যায়নি।', 'Not found.', 404);
        }
        $data['kind'] === 'kit' ? $visits->kit($visit, $data['kit']) : $visits->check($visit, Tenant::member(), $data['kind']);

        return response()->json(['ok' => true]);
    }

    /** A job of a bridal file that was given to them. */
    public function job(BridalCheck $check): JsonResponse
    {
        if ($check->member_id !== Tenant::member()->id) {
            throw new Refused('NOT_FOUND', 'পাওয়া যায়নি।', 'Not found.', 404);
        }
        $check->update(['done_at' => now(), 'done_by' => Tenant::member()->id]);

        return response()->json(['ok' => true]);
    }

    /** Begins or finishes a booking they work on. */
    public function status(Request $request, Booking $booking, Bookings $bookings): JsonResponse
    {
        $data = $request->validate(['status' => 'required|in:serving,done', 'version' => 'nullable|integer']);
        if (! $booking->items()->where('member_id', Tenant::member()->id)->exists()) {
            throw new Refused('NOT_FOUND', 'পাওয়া যায়নি।', 'Not found.', 404);
        }
        $bookings->to($booking, $data['status'], null, $data['version'] ?? null);

        return response()->json(['ok' => true]);
    }

    /** Whoever books may have typed a number into the note. */
    private static function withoutNumbers(?string $note): ?string
    {
        return $note === null ? null : preg_replace('/\+?[0-9০-৯](?:[\s().-]*[0-9০-৯]){6,}/u', '…', $note);
    }

    /** A name that is only a number is the number of a customer. */
    private static function shortName(?string $name): ?string
    {
        return $name === null || preg_match('/[0-9০-৯](?:[\s().-]*[0-9০-৯]){4}/u', $name) ? null : $name;
    }
}
