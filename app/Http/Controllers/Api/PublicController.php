<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\Refused;
use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Branch;
use App\Models\BridalEvent;
use App\Models\BridalFile;
use App\Models\Customer;
use App\Models\Deposit;
use App\Models\Member;
use App\Models\Offer;
use App\Models\Photo;
use App\Models\Rating;
use App\Models\Salon;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\Token;
use App\Services\Bookings;
use App\Services\Bridal;
use App\Services\Planner;
use App\Services\Pushes;
use App\Services\Quality;
use App\Services\Queue;
use App\Support\Phone;
use App\Support\Picture;
use App\Support\Platform;
use App\Support\Tenant;
use App\Support\Texts;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/** The booking page of a salon, and the TV in its waiting room. Open to everybody, so it tells only what a visitor may know. */
class PublicController extends Controller
{
    private const OPEN_REQUESTS = 2;

    public function __construct(private readonly Bookings $bookings) {}

    public function salon(string $slug): JsonResponse
    {
        $salon = $this->find($slug);
        $prices = (bool) $salon->setting('online_prices');
        $services = Service::with('prices')->where('is_active', true)->where('is_online', true)->orderBy('sort')->get();

        return response()->json([
            'brand' => Platform::brand(), 'salon' => ['name' => $salon->name, 'phone' => Tenant::branch()->phone ?? $salon->phone, 'address' => Tenant::branch()->address ?? $salon->address, 'logo' => $salon->logoUrl(), 'note' => $salon->setting('online_note')],
            'takes' => $this->takes($salon), 'days' => (int) $salon->setting('online_days'), 'deposit' => (int) $salon->setting('deposit'), 'wallets' => $this->wallets($salon),
            'branch' => Tenant::branch()->id, 'branches' => Branch::where('is_active', true)->orderBy('sort')->orderBy('id')->get(['id', 'name', 'address']),
            'hours' => Tenant::branch()->hours, 'closed_dates' => Tenant::branch()->closed_dates ?? [],
            'categories' => ServiceCategory::whereIn('id', $services->pluck('service_category_id')->unique())->orderBy('sort')->get(['id', 'name', 'name_en']),
            'services' => $services->map(fn (Service $s): array => ['id' => $s->id, 'category_id' => $s->service_category_id, 'name' => $s->name, 'name_en' => $s->name_en, 'minutes' => $s->minutes(), 'by_length' => in_array($s->price_by, ['length', 'both'], true),
                'price' => $prices ? $s->priceRange() : null])->all(),
            'people' => $salon->setting('online_staff') ? $this->people()->map(fn (Member $m): array => ['id' => $m->id, 'name' => $m->name, 'service_ids' => $m->services->modelKeys()])->all() : [],
            'offers' => Offer::where('is_active', true)->where('is_online', true)->where(fn ($q) => $q->whereNull('to_day')->orWhereDate('to_day', '>=', today()))->orderBy('id')->get(['name', 'percent', 'amount', 'min_total', 'service_ids', 'who', 'from_day', 'to_day', 'weekdays', 'from_min', 'to_min']),
            'gallery' => $this->shown()->orderByDesc('id')->limit(12)->get()->map(fn (Photo $p): array => ['uuid' => $p->uuid, 'kind' => $p->kind, 'service_id' => $p->service_id])->all(),
            'genders' => $this->people()->pluck('gender')->filter()->unique()->count() > 1,
            // Says when the page was opened. A form sent within seconds was not filled in by a person.
            'ticket' => Crypt::encryptString(json_encode(['salon' => $salon->id, 'at' => time()])),
        ]);
    }

    /** A picture of the gallery. Only what the customer allowed for promotion and the salon chose to show, and only as long as that is so. */
    public function photo(string $slug, string $uuid): Response
    {
        $this->find($slug);

        return response(Picture::unlock(PhotoController::path($this->shown()->where('uuid', $uuid)->firstOrFail())))->header('Content-Type', 'image/jpeg')->header('Cache-Control', 'private, no-store')->header('X-Content-Type-Options', 'nosniff');
    }

    private function shown(): Builder
    {
        return Photo::whereIn('kind', ['before', 'after'])->where('consent', 'promo')->where('is_shown', true);
    }

    public function times(Request $request, string $slug): JsonResponse
    {
        $salon = $this->find($slug);
        $data = $request->validate(['day' => 'required|date_format:Y-m-d', 'services' => 'required|array|min:1|max:6', 'services.*' => 'integer', 'member_id' => 'nullable|integer', 'gender' => 'nullable|in:female,male']);
        $day = Carbon::parse($data['day']);
        if (! $this->takes($salon) || $day->lt(today()) || $day->gt(today()->addDays((int) $salon->setting('online_days')))) {
            return response()->json(['times' => []]);
        }

        return response()->json(['times' => array_map(fn (Carbon $t): string => $t->format('H:i'), $this->free($salon, $day, $this->wanted($data)))]);
    }

    /** Asks for a time. It takes nobody's time until the salon accepts it. */
    public function ask(Request $request, string $slug): JsonResponse
    {
        $salon = $this->find($slug);
        $data = $request->validate(['uuid' => 'required|uuid', 'ticket' => 'required|string|max:1000', 'website' => 'nullable|string|max:200', 'name' => 'required|string|min:2|max:80', 'phone' => 'required|string|max:20', 'start' => 'required|date', 'note' => 'nullable|string|max:300',
            'services' => 'required|array|min:1|max:6', 'services.*' => 'integer', 'length' => 'nullable|in:short,medium,long,extra', 'member_id' => 'nullable|integer', 'gender' => 'nullable|in:female,male']);
        if (! $this->takes($salon)) {
            throw new Refused('CLOSED', 'এখন অনলাইনে বুকিং নেওয়া হচ্ছে না।', 'Online booking is closed now.');
        }
        $this->human($data, $salon);
        $phone = Phone::clean($data['phone']) ?? throw new Refused('PHONE', 'মোবাইল নম্বরটি ঠিক নেই। ১১ সংখ্যার নম্বর দিন।', 'The mobile number is not right. Enter 11 digits.');
        if ($same = Booking::where('uuid', $data['uuid'])->first()) {
            return response()->json(['code' => $same->code], 201);
        }
        $known = Customer::where('phone', $phone)->first();
        if ($known?->is_blocked || ($known && $known->bookings()->where('status', 'requested')->where('starts_at', '>', now())->count() >= self::OPEN_REQUESTS)) {
            // The same answer for both, so nobody learns that they are blocked.
            throw new Refused('ENOUGH', 'এই নম্বরের আগের অনুরোধ এখনো অপেক্ষায় আছে। পার্লারে ফোন করুন।', 'Earlier requests of this number are still waiting. Please call the salon.', 429);
        }
        $start = Carbon::parse($data['start']);
        $wanted = $this->wanted($data);
        if (! collect($this->free($salon, $start->copy()->startOfDay(), $wanted))->contains(fn (Carbon $t): bool => $t->eq($start))) {
            throw new Refused('BUSY', 'এই সময়টি এইমাত্র নেওয়া হয়ে গেছে। আরেকটি সময় বাছুন।', 'This time was just taken. Please choose another one.', 409);
        }
        // Whoever has the number is not the reason to show or change what the salon wrote about them.
        $customer = $known ?? $this->bookings->customer(null, $data['name'], $phone);
        $note = trim(($known && $known->name !== $data['name'] ? "নাম দিয়েছেন: {$data['name']}। " : '').($data['note'] ?? ''));
        $booking = $this->bookings->create(['uuid' => $data['uuid'], 'branch' => Tenant::branch(), 'customer' => $customer, 'source' => 'online', 'status' => 'requested', 'start' => $start, 'want_gender' => $data['gender'] ?? null, 'note' => $note ?: null],
            array_map(fn (array $one): array => array_filter(['service_id' => $one['service']->id, 'member_id' => $one['member'], 'length' => $data['length'] ?? null]), $wanted));
        Pushes::later(Member::where('is_active', true)->where(fn ($q) => $q->where('role', 'owner')->orWhere(fn ($q) => $q->whereIn('role', ['manager', 'reception'])->where('branch_id', $booking->branch_id)))->pluck('id'),
            'অনলাইনে নতুন বুকিংয়ের অনুরোধ', Texts::time($start).': '.$booking->items->pluck('name')->implode(', '), 'requests', "ask-{$booking->id}");

        return response()->json(['code' => $booking->code], 201);
    }

    /** The page that says whether the salon has accepted. The code is known only to whoever asked. */
    public function status(string $slug, string $code): JsonResponse
    {
        $salon = $this->find($slug);
        $booking = Booking::with('items', 'deposits')->where('code', $code)->firstOrFail();
        $deposit = $booking->deposits->sortByDesc('id')->first();

        return response()->json(['brand' => Platform::brand(), 'salon' => ['name' => $salon->name, 'phone' => $salon->phone, 'address' => $salon->address, 'logo' => $salon->logoUrl()], 'status' => $booking->status, 'starts_at' => $booking->starts_at->format('Y-m-d\TH:i'),
            'services' => $booking->items->pluck('name')->all(), 'reason' => $booking->status === 'cancelled' ? $booking->cancel_reason : null, 'ask' => (int) $salon->setting('deposit'), 'wallets' => $this->wallets($salon),
            'deposit' => $deposit ? ['status' => $deposit->status, 'amount' => $deposit->amount, 'method' => $deposit->method, 'trx' => $deposit->trx] : null]);
    }

    public function deposit(Request $request, string $slug, string $code): JsonResponse
    {
        $this->find($slug);
        $booking = Booking::with('deposits')->where('code', $code)->whereIn('status', ['requested', 'confirmed'])->firstOrFail();
        $data = $request->validate(['method' => 'required|in:bkash,nagad,bank', 'trx' => ['required', 'string', 'regex:/^[A-Za-z0-9]{6,30}$/'], 'amount' => 'required|integer|between:1000,10000000']);
        $trx = strtoupper($data['trx']);
        if ($booking->deposits->where('status', '!=', 'refused')->isNotEmpty()) {
            throw new Refused('HAVE_ONE', 'এই বুকিংয়ের একটি TrxID আগেই দেওয়া হয়েছে।', 'A TrxID was already sent for this booking.', 409);
        }
        if ($booking->deposits->count() >= 5 || Deposit::where(['method' => $data['method'], 'trx' => $trx])->exists()) {
            throw new Refused('TRX_USED', 'এই TrxID নেওয়া যাচ্ছে না। ঠিকভাবে লিখেছেন কি না দেখুন, অথবা পার্লারে ফোন করুন।', 'This TrxID cannot be used. Check it, or call the salon.', 409);
        }
        Deposit::create(['booking_id' => $booking->id, 'method' => $data['method'], 'trx' => $trx, 'amount' => $data['amount']]);

        return response()->json(['ok' => true], 201);
    }

    /** The quotation of a bridal file, for whoever has its link. */
    public function quote(string $code): JsonResponse
    {
        $file = $this->file($code);
        $salon = Tenant::salon();
        $money = Bridal::money($file);
        $sums = Bridal::amounts($file);

        return response()->json(['brand' => Platform::brand(), 'salon' => ['name' => $salon->name, 'phone' => $salon->phone, 'address' => $salon->address, 'logo' => $salon->logoUrl()], 'wallets' => $this->wallets($salon),
            'number' => $file->number, 'customer' => $file->customer->name, 'status' => $file->status, 'valid_until' => $file->valid_until?->format('Y-m-d'), 'accepted' => array_diff_key(Bridal::accepted($file) ?? [], ['how' => 1]) ?: null,
            'events' => $file->events->map(fn (BridalEvent $e): array => ['kind' => $e->kind, 'starts_at' => ($e->booking ?? $e)->starts_at->format('Y-m-d\TH:i'), 'ready_at' => $e->ready_at?->format('Y-m-d\TH:i'), 'at_home' => $e->at_home, 'charge' => $e->charge, 'total' => $sums[$e->id]['total'],
                'items' => $e->items->map(fn ($i): array => ['name' => $i->name, 'for_whom' => $i->for_whom, 'price' => $i->price])->all()])->all(),
            'discount' => $file->discount, 'total' => $money['total'], 'paid' => $money['paid'], 'remaining' => $money['remaining'], 'dues' => $file->dues->map(fn ($d): array => ['day' => $d->day->format('Y-m-d'), 'amount' => $d->amount])->all(), 'terms' => $file->terms]);
    }

    /** The customer says yes. What they said yes to is kept word for word, with the time. */
    public function accept(Request $request, string $code, Bridal $bridal): JsonResponse
    {
        $data = $request->validate(['name' => 'required|string|min:2|max:120', 'agree' => 'accepted', 'total' => 'required|integer']);
        $file = $this->file($code);
        if (Bridal::money($file)['total'] !== $data['total']) {
            throw new Refused('CHANGED', 'কোটেশনটি এইমাত্র বদলেছে। পাতাটি আবার খুলে দেখে নিন।', 'The quotation has just changed. Open the page again and look at it.', 409);
        }
        $bridal->accept($file, $data['name'], 'online');

        return response()->json(['ok' => true], 201);
    }

    public const STARS = ['stars' => 'required|array|min:1|max:30', 'stars.*' => 'integer|between:1,5', 'comment' => 'nullable|string|max:600'];

    /** How was it? For whoever has the link of a bill. The work and who did it, and nothing about money. */
    public function rating(string $code): JsonResponse
    {
        $rating = $this->ratingOf($code);
        $salon = Tenant::salon();

        return response()->json(['brand' => Platform::brand(), 'salon' => ['name' => $salon->name, 'phone' => $salon->phone, 'address' => $salon->address, 'logo' => $salon->logoUrl()], 'day' => $rating->bill->day->format('Y-m-d'), 'done' => $rating->rated_at !== null, 'open' => Quality::open($rating->bill),
            'items' => $rating->bill->items->where('kind', 'service')->map(fn ($i): array => ['id' => $i->id, 'name' => $i->name, 'staff' => $i->shares->pluck('member.name')->all()])->values()]);
    }

    public function rate(Request $request, string $code, Quality $quality): JsonResponse
    {
        $data = $request->validate(self::STARS);
        $quality->rate($this->ratingOf($code), $data['stars'], $data['comment'] ?? null, 'online');

        return response()->json(['ok' => true], 201);
    }

    private function ratingOf(string $code): Rating
    {
        $rating = Rating::withoutGlobalScopes()->where('code', $code)->firstOrFail();
        Tenant::use(Salon::findOrFail($rating->salon_id));

        return $rating->load('bill.items.shares.member');
    }

    private function file(string $code): BridalFile
    {
        // The code is what leads to the salon here, so it is looked up in all of them.
        $file = BridalFile::withoutGlobalScopes()->where('code', $code)->firstOrFail();
        Tenant::use(Salon::findOrFail($file->salon_id));

        return Bridal::load($file);
    }

    /** Numbers only: who waits, who is served, and nothing about them. */
    public function tv(string $key): JsonResponse
    {
        $salon = Salon::where('tv_key', $key)->firstOrFail();
        Tenant::use($salon);
        $branch = $this->branch();
        $tokens = Queue::ofDay($branch);
        $waits = Queue::waits($branch, $tokens);

        return response()->json(['brand' => Platform::brand(), 'salon' => ['name' => $salon->name, 'logo' => $salon->logoUrl()],
            'serving' => $tokens->where('status', 'serving')->sortByDesc('called_at')->map(fn (Token $t): array => ['number' => $t->number, 'place' => $t->booking?->items->first()?->place?->name, 'at' => $t->called_at?->timestamp])->values()->all(),
            'waiting' => $tokens->where('status', 'waiting')->map(fn (Token $t): array => ['number' => $t->number, 'wait' => $waits[$t->id] ?? null])->values()->all()]);
    }

    // ------------------------------------------------------------------ inside

    private function find(string $slug): Salon
    {
        $salon = Salon::where('slug', $slug)->firstOrFail();
        Tenant::use($salon);
        $this->branch();

        return $salon;
    }

    /** The branch the visitor chose, or the first one. */
    private function branch(): Branch
    {
        $open = Branch::where('is_active', true)->orderBy('sort')->orderBy('id')->get();
        $branch = $open->firstWhere('id', (int) request()->input('branch')) ?? $open->firstOrFail();
        Tenant::at($branch);

        return $branch;
    }

    private function takes(Salon $salon): bool
    {
        return $salon->setting('online') && $salon->isRunning();
    }

    private function people(): Collection
    {
        return Member::with('services:id')->where('branch_id', Tenant::branch()->id)->where('is_active', true)->where('takes_bookings', true)->orderBy('sort')->orderBy('id')->get();
    }

    /** @return array<string, ?string> */
    private function wallets(Salon $salon): array
    {
        $wallets = $salon->setting('wallets');

        return ['bkash' => $wallets['bkash'] ?? null, 'nagad' => $wallets['nagad'] ?? null, 'qr' => isset($wallets['qr']) ? url("media/{$salon->uuid}/{$wallets['qr']}") : null];
    }

    /** @return list<array{service: Service, member: ?int, gender: ?string}> */
    private function wanted(array $data): array
    {
        $services = Service::with('prices')->where('is_active', true)->where('is_online', true)->findMany($data['services'])->keyBy('id');
        if ($services->count() !== count(array_unique($data['services']))) {
            throw new Refused('GONE', 'সার্ভিসটি আর নেই। পেজটি আবার খুলুন।', 'That service is no longer there. Open the page again.');
        }
        $member = Tenant::salon()->setting('online_staff') ? ($data['member_id'] ?? null) : null;

        return array_map(fn ($id): array => ['service' => $services[$id], 'member' => $member, 'gender' => $member ? null : ($data['gender'] ?? null)], $data['services']);
    }

    /** @return list<Carbon> */
    private function free(Salon $salon, Carbon $day, array $wanted): array
    {
        return (new Planner(Tenant::branch(), $day))->times($wanted, (int) $salon->setting('step'), now()->addMinutes((int) $salon->setting('online_notice')));
    }

    /** No puzzles for people: a hidden field only machines fill in, and the time the form was open. The number of requests is limited in the route. */
    private function human(array $data, Salon $salon): void
    {
        try {
            $ticket = json_decode(Crypt::decryptString($data['ticket']), true);
            $good = $ticket['salon'] === $salon->id && time() - $ticket['at'] >= 4 && time() - $ticket['at'] <= 6 * 3600;
        } catch (Throwable) {
            $good = false;
        }
        if (! $good || filled($data['website'] ?? null)) {
            throw new Refused('AGAIN', 'অনুরোধটি পাঠানো যায়নি। পেজটি আবার খুলে চেষ্টা করুন।', 'The request was not sent. Open the page again and retry.');
        }
    }
}
