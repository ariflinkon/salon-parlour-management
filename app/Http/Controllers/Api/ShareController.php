<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\Refused;
use App\Http\Controllers\Controller;
use App\Models\Bill;
use App\Models\Booking;
use App\Models\Message;
use App\Services\Messenger;
use App\Support\Phone;
use App\Support\Platform;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class ShareController extends Controller
{
    /** Counts that the share button was used. The WhatsApp of the salon sends the message itself. */
    public function count(Request $request): JsonResponse
    {
        $event = $request->validate(['event' => 'required|in:confirm,reminder,receipt,due,quote,instalment,rate,rental,gift,away,again,birthday,pass'])['event'];
        isset(Platform::allowed(Tenant::salon())['share']) || throw new Refused('NOT_FOUND', 'পাওয়া যায়নি।', 'Not found.', 404);
        Message::create(['id' => (string) Str::uuid(), 'channel' => 'share', 'event' => $event, 'address' => '', 'body' => '', 'state' => 'sent', 'month' => now()->format('Y-m')]);

        return response()->json(['ok' => true]);
    }

    /** Sends through an automatic channel. For a salon that does not have it, there is no such address. */
    public function send(Request $request, Messenger $messenger): JsonResponse
    {
        $channel = (string) $request->input('channel');
        in_array($channel, ['sms', 'whatsapp'], true) && isset(Platform::allowed(Tenant::salon())[$channel]) || throw new Refused('NOT_FOUND', 'পাওয়া যায়নি।', 'Not found.', 404);
        $data = $request->validate(['event' => 'required|in:confirm,reminder,receipt,due', 'id' => 'required|integer']);
        $about = in_array($data['event'], ['confirm', 'reminder'], true) ? Booking::with('items', 'customer')->findOrFail($data['id']) : Bill::with('customer')->findOrFail($data['id']);
        $phone = Phone::clean($about->customer?->phone) ?? throw new Refused('PHONE', 'কাস্টমারের মোবাইল নম্বর নেই।', 'The customer has no mobile number.');
        $messenger->queue($channel, $data['event'], $phone, $about instanceof Booking ? Messenger::ofBooking($data['event'], $about) : Messenger::ofBill($data['event'], $about), $about->id);

        return response()->json(['ok' => true], 202);
    }
}
