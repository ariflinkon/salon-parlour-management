<?php

namespace App\Support;

use App\Http\Controllers\Api\ClubController;
use App\Models\Bill;
use App\Models\BillItem;
use App\Models\Booking;
use App\Models\BookingItem;
use App\Models\Customer;
use App\Models\HomeVisit;
use App\Models\Leave;
use App\Models\Member;
use App\Models\PaySlip;
use App\Models\Service;
use App\Models\StaffPayment;
use App\Models\Token;
use App\Models\VisitCheck;
use App\Services\Quality;

/** What the app is told about each thing. A phone number leaves only through customer(), which staff never reach. */
class Show
{
    public const TIME = 'Y-m-d\TH:i';

    /** @return array<string, mixed>|null */
    public static function customer(?Customer $customer): ?array
    {
        if ($customer === null) {
            return null;
        }
        $all = ['id' => $customer->id, 'name' => $customer->name];

        return self::seesPhones() ? $all + ['phone' => $customer->phone, 'gender' => $customer->gender, 'note' => $customer->note, 'is_blocked' => $customer->is_blocked, 'birthday' => $customer->birthday, 'wants_offers' => $customer->wants_offers ?? true] : $all;
    }

    public static function seesPhones(): bool
    {
        return Tenant::member()?->hasRole('owner', 'manager', 'reception') ?? false;
    }

    /** @return array<string, mixed> */
    public static function booking(Booking $booking): array
    {
        return [
            'id' => $booking->id, 'uuid' => $booking->uuid, 'code' => $booking->code, 'source' => $booking->source, 'status' => $booking->status, 'day' => $booking->day->format('Y-m-d'),
            'starts_at' => $booking->starts_at->format(self::TIME), 'ends_at' => $booking->ends_at->format(self::TIME), 'want_gender' => $booking->want_gender, 'note' => $booking->note, 'cancel_reason' => $booking->cancel_reason,
            'series' => $booking->series !== null, 'reminded_at' => $booking->reminded_at?->format(self::TIME), 'version' => $booking->version ?? 1, 'customer' => self::customer($booking->customer),
            'items' => $booking->items->map(self::item(...))->all(),
            'visit' => self::visit($booking->visit), 'event' => $booking->event ? ['file_id' => $booking->event->bridal_file_id, 'kind' => $booking->event->kind] : null,
            'deposits' => self::seesPhones() && $booking->relationLoaded('deposits') ? $booking->deposits->map(fn ($d): array => ['id' => $d->id, 'method' => $d->method, 'trx' => $d->trx, 'amount' => $d->amount, 'status' => $d->status])->all() : [],
        ];
    }

    /** Work at the home of the customer. @return array<string, mixed>|null */
    public static function visit(?HomeVisit $visit): ?array
    {
        return $visit ? ['id' => $visit->id, 'area_id' => $visit->area_id, 'area' => $visit->area?->name, 'address' => $visit->address, 'contact' => $visit->contact, 'travel_min' => $visit->travel_min, 'charge' => $visit->charge, 'kit' => $visit->kit,
            'checks' => $visit->checks->map(fn (VisitCheck $c): array => ['member_id' => $c->member_id, 'kind' => $c->kind, 'at' => $c->at->format(self::TIME)])->all()] : null;
    }

    /** @return array<string, mixed> */
    public static function item(BookingItem $item): array
    {
        return ['id' => $item->id, 'service_id' => $item->service_id, 'name' => $item->name, 'member_id' => $item->member_id, 'place_id' => $item->place_id, 'length' => $item->length, 'starts_at' => $item->starts_at->format(self::TIME),
            'work_min' => $item->work_min, 'wait_min' => $item->wait_min, 'finish_min' => $item->finish_min] + (self::seesPhones() ? ['price' => $item->price] : []);
    }

    /** @return array<string, mixed> */
    public static function token(Token $token, ?int $wait = null): array
    {
        return ['id' => $token->id, 'uuid' => $token->uuid, 'number' => $token->number, 'name' => $token->customer?->name ?? $token->name, 'customer' => self::customer($token->customer), 'services' => $token->services, 'member_id' => $token->member_id,
            'want_gender' => $token->want_gender, 'status' => $token->status, 'wait' => $wait, 'created_at' => $token->created_at->format(self::TIME), 'called_at' => $token->called_at?->format(self::TIME), 'booking_id' => $token->booking_id];
    }

    /** @return array<string, mixed> */
    public static function service(Service $service): array
    {
        return ['id' => $service->id, 'category_id' => $service->service_category_id, 'name' => $service->name, 'name_en' => $service->name_en, 'work_min' => $service->work_min, 'wait_min' => $service->wait_min, 'finish_min' => $service->finish_min,
            'place' => $service->place, 'price' => $service->price, 'price_by' => $service->price_by, 'is_online' => $service->is_online, 'is_active' => $service->is_active, 'sort' => $service->sort, 'again_days' => $service->again_days, 'patch_test' => (bool) $service->patch_test,
            'prices' => $service->prices->map(fn ($p): array => ['length' => $p->length, 'level' => $p->level, 'price' => $p->price])->all()];
    }

    /** @return array<string, mixed> */
    public static function member(Member $member, bool $private = false): array
    {
        return ['id' => $member->id, 'name' => $member->name, 'role' => $member->role, 'gender' => $member->gender, 'level' => $member->level, 'takes_bookings' => $member->takes_bookings, 'is_active' => $member->is_active, 'hours' => $member->hours,
            'sort' => $member->sort, 'service_ids' => $member->services->modelKeys()] + ($private ? ['phone' => $member->phone, 'has_pin' => $member->pin !== null] : []);
    }

    /** @return array<string, mixed> */
    public static function slip(PaySlip $slip): array
    {
        return $slip->only('id', 'number', 'month', 'facts', 'net', ...array_keys(PaySlip::PARTS)) + ['made_at' => $slip->created_at->format(self::TIME), 'due' => $slip->due(), 'payments' => $slip->payments->map(self::staffPayment(...))->all()];
    }

    /** @return array<string, mixed> */
    public static function staffPayment(StaffPayment $p): array
    {
        return $p->only('id', 'kind', 'method', 'amount', 'trx', 'note', 'undoes') + ['day' => $p->day->format('Y-m-d')];
    }

    /** @return array<string, mixed> */
    public static function leave(Leave $leave): array
    {
        return $leave->only('id', 'kind', 'is_paid', 'status', 'reason') + ['from_day' => $leave->from_day->format('Y-m-d'), 'to_day' => $leave->to_day->format('Y-m-d')];
    }

    /** @return array<string, mixed> */
    public static function bill(Bill $bill, bool $whole = true): array
    {
        $head = ['id' => $bill->id, 'uuid' => $bill->uuid, 'bridal_file_id' => $bill->bridal_file_id, 'number' => $bill->number, 'status' => $bill->status, 'issued_at' => $bill->issued_at->format(self::TIME), 'customer' => self::customer($bill->customer), 'subtotal' => $bill->subtotal, 'discount' => $bill->discount,
            'tips' => $bill->tips, 'vat' => $bill->vat ?? 0, 'total' => $bill->total, 'paid' => $bill->paid(), 'refunded' => $bill->refunded(), 'due' => $bill->due(), 'was_offline' => $bill->was_offline];

        return $whole ? $head + [
            'added' => (int) $bill->items->sum('added'), 'offers' => $bill->offers->map(fn ($o): array => ['kind' => $o->kind, 'name' => $o->name, 'amount' => $o->amount])->all(), 'cards' => $bill->cards->map(ClubController::card(...))->all(),
            'booking_id' => $bill->booking_id, 'discount_reason' => $bill->discount_reason, 'void_reason' => $bill->void_reason, 'voided_at' => $bill->voided_at?->format(self::TIME), 'made_by' => $bill->maker?->name,
            'items' => $bill->items->map(fn (BillItem $i): array => ['id' => $i->id, 'kind' => $i->kind, 'name' => $i->name, 'qty' => $i->qty, 'unit_price' => $i->unit_price, 'discount' => $i->discount, 'total' => $i->total, 'added' => $i->added ?? 0, 'by_pass' => $i->pass_item_id !== null,
                'refunded' => (int) $bill->refunds->where('bill_item_id', $i->id)->sum('amount'), 'staff' => $i->shares->map(fn ($s): array => ['member_id' => $s->member_id, 'name' => $s->member->name, 'share' => $s->share])->all(),
                'service_id' => $i->service_id, 'uses' => $i->uses->map(fn ($u): array => ['product_id' => $u->product_id, 'name' => $u->product->name, 'unit' => $u->product->unit, 'planned' => $u->planned, 'used' => $u->used, 'reason' => $u->reason, 'by_recipe' => $u->by_recipe] + (Tenant::member()?->hasRole('owner', 'manager') ? ['cost' => $u->cost] : []))->all(),
                'redos' => $i->redos->map(fn ($r): array => ['day' => $r->day->format('Y-m-d'), 'by' => $r->member->name, 'reason' => $r->reason])->all()])->all(),
            'can_rate' => Quality::open($bill), 'rating' => $bill->rating?->rated_at ? ['at' => $bill->rating->rated_at->format(self::TIME), 'source' => $bill->rating->source, 'comment' => $bill->rating->comment, 'stars' => $bill->rating->items->pluck('stars', 'bill_item_id')] : null,
            'tip_lines' => $bill->tipLines->map(fn ($t): array => ['member_id' => $t->member_id, 'name' => $t->member->name, 'amount' => $t->amount])->all(),
            'payments' => $bill->payments->map(fn ($p): array => ['id' => $p->id, 'kind' => $p->kind, 'method' => $p->method, 'amount' => $p->amount, 'trx' => $p->trx, 'at' => $p->created_at->format(self::TIME)])->all(),
        ] : $head;
    }
}
