<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\Refused;
use App\Http\Controllers\Controller;
use App\Models\BridalCheck;
use App\Models\BridalDue;
use App\Models\BridalEvent;
use App\Models\BridalFile;
use App\Models\BridalItem;
use App\Models\Payment;
use App\Models\Photo;
use App\Services\Billing;
use App\Services\Bookings;
use App\Services\Bridal;
use App\Support\Picture;
use App\Support\Show;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class BridalController extends Controller
{
    private const TIME = 'Y-m-d\TH:i';

    private const METHODS = 'cash,bkash,nagad,rocket,card,bank';

    public function __construct(private readonly Bridal $bridal) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['status' => 'nullable|in:quote,booked,done,cancelled', 'q' => 'nullable|string|max:60', 'page' => 'nullable|integer|min:1']);
        $rows = BridalFile::query()->withMin(['events as first_day' => fn ($q) => $q->whereDate('starts_at', '>=', today())], 'starts_at')
            ->when($data['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($data['q'] ?? null, fn ($q, $text) => $q->whereHas('customer', fn ($q) => $q->where('name', 'like', self::like($text))->orWhere('phone', 'like', self::like($text))))
            // The next event first; files without one to come after them, the newest first.
            ->orderByRaw('first_day is null')->orderBy('first_day')->orderByDesc('id')->paginate(30);

        return response()->json(['files' => collect($rows->items())->map(fn (BridalFile $f): array => $this->short(Bridal::load($f)))->all(), 'more' => $rows->hasMorePages(), 'late' => $this->late()]);
    }

    /** How many brides there are on each day that is asked, for the form. */
    public function days(Request $request): JsonResponse
    {
        $data = $request->validate(['days' => 'required|array|max:12', 'days.*' => 'date_format:Y-m-d', 'file' => 'nullable|integer']);

        return response()->json(['most' => Tenant::salon()->setting('bridal_per_day'), 'days' => collect($data['days'])->unique()->mapWithKeys(fn (string $day): array => [$day => Bridal::brides(Tenant::branch()->id, $day, $data['file'] ?? null)])]);
    }

    public function show(BridalFile $file): JsonResponse
    {
        return $this->one(Bridal::load($file));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['uuid' => 'required|uuid'] + $this->rules());

        return $this->one($this->bridal->save(null, $this->withCustomer($data)), 201);
    }

    public function update(Request $request, BridalFile $file): JsonResponse
    {
        $data = $request->validate(['version' => 'nullable|integer'] + $this->rules());

        return $this->one($this->bridal->save($file, $this->withCustomer($data)));
    }

    /** The customer sits here and agrees; whoever serves them writes it down. */
    public function accept(Request $request, BridalFile $file): JsonResponse
    {
        $this->bridal->accept($file, $request->validate(['name' => 'required|string|min:2|max:120'])['name'], 'counter');

        return $this->one(Bridal::load($file->refresh()));
    }

    public function book(Request $request, BridalFile $file): JsonResponse
    {
        return $this->one($this->bridal->book($file, $request->validate(['version' => 'nullable|integer'])['version'] ?? null));
    }

    public function pay(Request $request, BridalFile $file): JsonResponse
    {
        $data = $request->validate(['uuid' => 'required|uuid', 'method' => 'required|in:'.self::METHODS, 'amount' => 'required|integer|min:100|max:1000000000', 'trx' => 'nullable|string|max:60']);
        $this->bridal->pay($file, $data['uuid'], $data['method'], $data['amount'], $data['trx'] ?? null);

        return $this->one(Bridal::load($file->refresh()));
    }

    /** A quotation without money can be closed by whoever made it. Once there is a booking or money, a manager decides. */
    public function cancel(Request $request, BridalFile $file): JsonResponse
    {
        $data = $request->validate(['uuid' => 'required|uuid', 'reason' => 'required|string|min:3|max:190', 'keep' => 'nullable|integer|min:0', 'return' => 'nullable|integer|min:0', 'method' => 'required_with:return|in:'.self::METHODS]);
        if (($file->status !== 'quote' || $file->held() > 0) && ! Tenant::member()->hasRole('owner', 'manager')) {
            throw new Refused('NOT_ALLOWED', 'বুক করা ফাইল বাতিল করতে মালিক বা ম্যানেজার লাগবে।', 'Only an owner or manager can cancel a booked file.', 403);
        }

        return $this->one($this->bridal->cancel($file, $data['reason'], $data['keep'] ?? 0, $data['return'] ?? 0, $data['method'] ?? 'cash', $data['uuid']));
    }

    /** Money that is held and that nothing in the file needs any more. */
    public function giveBack(Request $request, BridalFile $file, Billing $billing): JsonResponse
    {
        $data = $request->validate(['uuid' => 'required|uuid', 'method' => 'required|in:'.self::METHODS, 'amount' => 'required|integer|min:1', 'reason' => 'required|string|min:3|max:190']);
        if ($data['amount'] > Bridal::money($file)['over'] && Payment::where('uuid', $data['uuid'])->doesntExist()) {
            throw new Refused('TOO_MUCH', 'বাড়তি জমার চেয়ে বেশি ফেরত দেওয়া যায় না।', 'That is more than what is held beyond the total.');
        }
        $billing->returnAdvance($file->customer, $data['uuid'], $data['method'], $data['amount'], $data['reason'], $file);

        return $this->one(Bridal::load($file->refresh()));
    }

    // ------------------------------------------------------------------ the list of jobs, and pictures

    public function addCheck(Request $request, BridalFile $file): JsonResponse
    {
        abort_if($file->checks()->count() >= 60, 422);
        $file->checks()->create($request->validate(['text' => 'required|string|max:160', 'member_id' => ['nullable', 'integer', self::own('members')]]));

        return $this->one(Bridal::load($file));
    }

    public function check(Request $request, BridalFile $file, BridalCheck $check): JsonResponse
    {
        abort_if($check->bridal_file_id !== $file->id, 404);
        $data = $request->validate(['done' => 'sometimes|boolean', 'member_id' => ['sometimes', 'nullable', 'integer', self::own('members')]]);
        isset($data['done']) && $data += ['done_at' => $data['done'] ? now() : null, 'done_by' => $data['done'] ? Tenant::member()->id : null];
        $check->update(array_diff_key($data, ['done' => 1]));

        return $this->one(Bridal::load($file));
    }

    public function dropCheck(BridalFile $file, BridalCheck $check): JsonResponse
    {
        abort_if($check->bridal_file_id !== $file->id, 404);
        $check->delete();

        return $this->one(Bridal::load($file));
    }

    /** A picture of a look the bride likes. */
    public function photo(Request $request, BridalFile $file): JsonResponse
    {
        $data = $request->validate(['file' => 'required|file|max:12288', 'note' => 'nullable|string|max:200']);
        if ($file->photos()->count() >= 20) {
            throw new Refused('ENOUGH', 'একটি ফাইলে সর্বোচ্চ ২০টি ছবি রাখা যায়।', 'A file holds at most 20 pictures.');
        }
        Photo::checkRoom();
        $photo = new Photo(['uuid' => (string) Str::uuid(), 'customer_id' => $file->customer_id, 'bridal_file_id' => $file->id, 'kind' => 'idea', 'note' => $data['note'] ?? null, 'created_by' => Tenant::member()->id]);
        $photo->bytes = Picture::lock($request->file('file')->get(), PhotoController::path($photo));
        $photo->save();

        return $this->one(Bridal::load($file), 201);
    }

    // ------------------------------------------------------------------ inside

    /** @return array<string, mixed> */
    private function rules(): array
    {
        return [
            'customer_id' => ['nullable', 'integer', self::own('customers')], 'name' => 'nullable|string|max:120', 'phone' => 'nullable|string|max:20', 'package_id' => ['nullable', 'integer', self::own('bridal_packages')],
            'discount' => 'nullable|integer|min:0|max:1000000000', 'note' => 'nullable|string|max:1000', 'valid_until' => 'nullable|date_format:Y-m-d', 'terms' => 'required|array:cancel,change,refund', 'terms.cancel' => 'required|string|max:1000', 'terms.change' => 'required|string|max:1000', 'terms.refund' => 'required|string|max:1000',
            'dues' => 'nullable|array|max:12', 'dues.*.day' => 'required|date_format:Y-m-d', 'dues.*.amount' => 'required|integer|min:1|max:1000000000',
            'events' => 'required|array|min:1|max:12', 'events.*.id' => 'nullable|integer', 'events.*.kind' => 'required|in:'.implode(',', array_keys(Bridal::KINDS)), 'events.*.starts_at' => 'required|date', 'events.*.ready_at' => 'nullable|date', 'events.*.note' => 'nullable|string|max:500',
            'events.*.at_home' => 'nullable|boolean', 'events.*.area_id' => ['nullable', 'integer', self::own('areas')], 'events.*.address' => 'nullable|required_if:events.*.at_home,true|string|max:400', 'events.*.charge' => 'nullable|integer|min:0|max:100000000',
            'events.*.items' => 'required|array|min:1|max:30', 'events.*.items.*.service_id' => ['required', 'integer', self::own('services')], 'events.*.items.*.for_whom' => 'nullable|string|max:80', 'events.*.items.*.price' => 'required|integer|min:0|max:100000000',
            'events.*.items.*.member_id' => ['nullable', 'integer', self::own('members')], 'events.*.items.*.minutes' => 'nullable|integer|between:5,720', 'events.*.items.*.starts_at' => 'nullable|date',
        ];
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private function withCustomer(array $data): array
    {
        foreach ($data['events'] as $event) {
            foreach ([$event['ready_at'] ?? null, ...array_column($event['items'], 'starts_at')] as $time) {
                if ($time !== null && ! Carbon::parse($time)->isSameDay($event['starts_at'])) {
                    throw new Refused('ONE_DAY', 'একটি অনুষ্ঠানের সব কাজ একই দিনে হতে হবে।', 'All work of an event must be on the same day.');
                }
            }
        }
        $customer = app(Bookings::class)->customer($data['customer_id'] ?? null, $data['name'] ?? null, $data['phone'] ?? null, 'female')
            ?? throw new Refused('WHO', 'কাস্টমারের নাম লিখুন।', 'Enter the name of the customer.');

        return ['customer_id' => $customer->id] + $data;
    }

    /** @return array<string, mixed> */
    private function short(BridalFile $file): array
    {
        return ['id' => $file->id, 'number' => $file->number, 'code' => $file->code, 'status' => $file->status, 'customer' => Show::customer($file->customer), 'accepted' => Bridal::accepted($file), 'money' => Bridal::money($file), 'valid_until' => $file->valid_until?->format('Y-m-d'),
            'events' => $file->events->map(fn (BridalEvent $e): array => ['id' => $e->id, 'kind' => $e->kind, 'starts_at' => ($e->booking ?? $e)->starts_at->format(self::TIME), 'at_home' => $e->at_home])->all()];
    }

    /** Instalments whose day has come and that the money paid so far does not cover. @return list<array<string, mixed>> */
    private function late(): array
    {
        $files = BridalFile::where('status', 'booked')->whereHas('dues', fn ($q) => $q->whereDate('day', '<=', today()))->get();

        return $files->map(function (BridalFile $file): ?array {
            $file = Bridal::load($file);
            $money = Bridal::money($file);
            $short = min($money['remaining'], $file->dues->filter(fn (BridalDue $d) => $d->day->lte(today()))->sum('amount') - $money['paid']);

            return $short > 0 ? ['id' => $file->id, 'number' => $file->number, 'customer' => Show::customer($file->customer), 'amount' => $short] : null;
        })->filter()->values()->all();
    }

    private function one(BridalFile $file, int $status = 200): JsonResponse
    {
        $sums = Bridal::amounts($file);
        $file->loadMissing('events.items.bookingItem', 'events.booking.visit');

        return response()->json(['file' => $this->short($file) + [
            'version' => $file->version, 'package_id' => $file->bridal_package_id, 'discount' => $file->discount, 'terms' => $file->terms, 'note' => $file->note, 'cancel_reason' => $file->cancel_reason, 'created_at' => $file->created_at->format(self::TIME),
            'days' => $file->events->map(fn (BridalEvent $e): array => [
                'id' => $e->id, 'kind' => $e->kind, 'starts_at' => ($e->booking ?? $e)->starts_at->format(self::TIME), 'ready_at' => $e->ready_at?->format(self::TIME), 'at_home' => $e->at_home, 'area_id' => $e->area_id, 'address' => $e->address, 'charge' => $e->charge, 'note' => $e->note,
                'booking_id' => $e->booking_id, 'booking_status' => $e->booking?->status, 'closed' => Bridal::isClosed($e), 'visit' => Show::visit($e->booking?->visit), 'sum' => $sums[$e->id],
                // Once booked, the board says who and when.
                'items' => $e->items->map(fn (BridalItem $i): array => ['id' => $i->id, 'service_id' => $i->service_id, 'name' => $i->name, 'for_whom' => $i->for_whom, 'price' => $i->price, 'minutes' => $i->minutes, 'member_id' => $i->bookingItem?->member_id ?? $i->member_id,
                    'starts_at' => ($i->bookingItem ?? $i)->starts_at?->format(self::TIME), 'ends_at' => $i->bookingItem?->endsAt()->format(self::TIME), 'fixed' => $i->starts_at !== null])->all(),
            ])->all(),
            'dues' => $file->dues->map(fn (BridalDue $d): array => ['day' => $d->day->format('Y-m-d'), 'amount' => $d->amount])->all(),
            'checks' => $file->checks->map(fn (BridalCheck $c): array => ['id' => $c->id, 'text' => $c->text, 'member_id' => $c->member_id, 'done_at' => $c->done_at?->format(self::TIME)])->all(),
            'photos' => $file->photos->map(fn (Photo $p): array => ['uuid' => $p->uuid, 'note' => $p->note])->all(),
            'payments' => Payment::where('bridal_file_id', $file->id)->where('method', '!=', 'advance')->orderBy('id')->get()->map(fn (Payment $p): array => ['id' => $p->id, 'kind' => $p->kind, 'method' => $p->method, 'amount' => $p->amount, 'trx' => $p->trx, 'day' => $p->day->format('Y-m-d')])->all(),
            'bills' => $file->bills()->orderBy('id')->get()->map(fn ($b): array => ['id' => $b->id, 'number' => $b->number, 'status' => $b->status, 'total' => $b->total])->all(),
        ]], $status);
    }
}
