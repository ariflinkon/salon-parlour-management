<?php

namespace App\Services;

use App\Exceptions\Refused;
use App\Models\Bill;
use App\Models\Booking;
use App\Models\Message;
use App\Models\Salon;
use App\Support\Phone;
use App\Support\Platform;
use App\Support\Tenant;
use App\Support\Texts;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Automatic messages. A channel works only when a super admin switched it on for the product and for the package of the salon, up to the
 * number a month. SMS and WhatsApp go through accounts of this product, never through a phone or number of the shop.
 */
class Messenger
{
    /** Writes a message down to be sent by `salon:messages`. */
    public function queue(string $channel, string $event, string $address, string $body, ?int $ref = null): Message
    {
        $salon = Tenant::salon();
        $rule = $channel === 'share' ? null : (Platform::allowed($salon)[$channel] ?? null);
        if ($rule === null) {
            throw new Refused('NOT_FOUND', 'পাওয়া যায়নি।', 'Not found.', 404); // no hint that it exists
        }

        return DB::transaction(function () use ($salon, $rule, $channel, $event, $address, $body, $ref): Message {
            Salon::whereKey($salon->id)->lockForUpdate()->first();  // two at once cannot pass the quota together
            $month = now()->format('Y-m');
            if ($rule['quota'] !== null && Message::where(['channel' => $channel, 'month' => $month])->whereNotIn('state', ['failed', 'test'])->count() >= $rule['quota']) {
                throw new Refused('QUOTA', 'এই মাসের মেসেজের সীমা শেষ।', 'The messages of this month are used up.', 429);
            }
            $parts = $channel === 'sms' ? self::parts($body) : 1;
            $test = $rule['mode'] === 'test';

            return Message::create(['id' => (string) Str::uuid(), 'channel' => $channel, 'event' => $event, 'address' => $address, 'body' => $body, 'parts' => $parts, 'cost' => $test ? 0 : $parts * $rule['cost'],
                'state' => $test ? 'test' : 'queued', 'month' => $month, 'ref_id' => $ref]);
        });
    }

    /** SMS, WhatsApp or nothing, as the salon may. Never in the way of the work it belongs to. */
    public function auto(string $event, Booking|Bill $about): void
    {
        try {
            $phone = Phone::clean($about->customer?->phone);
            foreach ($phone === null ? [] : array_intersect(['whatsapp', 'sms'], array_keys(Platform::allowed(Tenant::salon()))) as $channel) {
                if (! Message::where(['channel' => $channel, 'event' => $event, 'ref_id' => $about->id])->exists()) {
                    $this->queue($channel, $event, $phone, $about instanceof Booking ? self::ofBooking($event, $about) : self::ofBill($event, $about), $about->id);
                }
            }
        } catch (Refused) {
            // The month is used up. The salon sees that in its settings.
        } catch (Throwable $e) {
            Log::error($e);
        }
    }

    /** @param list<Message> $messages */
    public function deliver(iterable $messages): int
    {
        $sent = 0;
        foreach ($messages as $message) {
            try {
                match ($message->channel) {
                    'sms' => $this->sms($message),
                    'whatsapp' => $this->whatsapp($message),
                    'email' => $this->email($message),
                };
                $message->update(['state' => 'sent', 'body' => '']);
                $sent++;
            } catch (Throwable $e) {
                $message->update(['state' => 'failed', 'cost' => 0, 'reason' => Str::limit($e->getMessage(), 190)]);
            }
        }

        return $sent;
    }

    public static function ofBooking(string $event, Booking $booking): string
    {
        $salon = Tenant::salon();

        return Texts::fill($event, ['name' => $booking->customer?->name ?? 'গ্রাহক', 'salon' => $salon->name, 'time' => Texts::time($booking->starts_at), 'services' => $booking->items->pluck('name')->join(', '),
            'address' => $salon->address ? "\nঠিকানা: {$salon->address}" : '', 'phone' => $salon->phone ? 'ফোন: '.$salon->phone : '']);
    }

    public static function ofBill(string $event, Bill $bill): string
    {
        $salon = Tenant::salon();
        $bill->loadMissing('items', 'payments', 'refunds', 'customer');

        return Texts::fill($event, ['name' => $bill->customer?->name ?? 'গ্রাহক', 'salon' => $salon->name, 'number' => Texts::digits($bill->number), 'date' => Texts::digits($bill->issued_at->locale('bn')->isoFormat('D MMMM YYYY')),
            'services' => $bill->items->map(fn ($item): string => $item->name.': '.Texts::taka($item->unit_price * $item->qty))->join("\n"), 'total' => Texts::taka($bill->total), 'paid' => Texts::taka($bill->paid()),
            'due' => $bill->due() ? "\nবকেয়া: ".Texts::taka($bill->due()) : '', 'due_amount' => Texts::taka($bill->due()), 'phone' => $salon->phone ? 'ফোন: '.$salon->phone : '']);
    }

    /** How many SMS a text is: Bangla letters take 70 in one and 67 in each of several. */
    public static function parts(string $text): int
    {
        $length = mb_strlen($text);
        [$one, $more] = preg_match('/^[\x00-\x7F]*$/', $text) ? [160, 153] : [70, 67];

        return $length <= $one ? 1 : (int) ceil($length / $more);
    }

    // ------------------------------------------------------------------ carriers

    /** @return array<string, mixed> with the key readable */
    private static function carrier(string $name): array
    {
        $account = (Platform::get('carriers') ?? [])[$name] ?? [];
        if (blank($account['key'] ?? null)) {
            throw new RuntimeException('The account of this channel is not set up.');
        }

        return ['key' => Crypt::decryptString($account['key'])] + $account;
    }

    private function sms(Message $message): void
    {
        $account = self::carrier('sms');
        parse_str((string) $account['fields'], $fields);
        $fields = array_map(fn ($value): string => strtr((string) $value, ['{key}' => $account['key'], '{sender}' => $account['sender'] ?? '', '{to}' => '88'.$message->address, '{text}' => $message->body]), $fields);
        $answer = $account['method'] === 'GET' ? Http::timeout(15)->get($account['url'], $fields) : Http::timeout(15)->asForm()->post($account['url'], $fields);
        if (! $answer->successful() || (filled($account['ok'] ?? null) && ! str_contains($answer->body(), $account['ok']))) {
            throw new RuntimeException('The SMS company said no: '.Str::limit(str_replace($account['key'], '…', $answer->body()), 120));
        }
    }

    private function whatsapp(Message $message): void
    {
        $account = self::carrier('whatsapp');
        // A variable of a template may not hold line breaks.
        Http::timeout(15)->withToken($account['key'])->post("https://graph.facebook.com/v26.0/{$account['phone_id']}/messages", [
            'messaging_product' => 'whatsapp', 'to' => '88'.$message->address, 'type' => 'template',
            'template' => ['name' => $account['template'], 'language' => ['code' => $account['language'] ?: 'bn'], 'components' => [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => preg_replace('/\s*\n\s*/', ' । ', $message->body)]]]]],
        ])->throw();
    }

    private function email(Message $message): void
    {
        $salon = Salon::findOrFail($message->salon_id);
        $answer = app(Hub::class)->call('messages', ['user' => $salon->hub_user_id, 'license' => $salon->access['license'] ?? '', 'messages' => [
            ['id' => $message->id, 'channel' => 'email', 'to' => $message->address, 'subject' => $salon->name, 'body' => $salon->name."\n\n".$message->body],
        ]], 15);
        $state = $answer['messages'][0] ?? null;
        if (in_array($state['state'] ?? 'failed', ['failed', 'refused'], true)) {
            throw new RuntimeException((string) ($state['reason'] ?? 'NOT_ACCEPTED'));
        }
    }
}
