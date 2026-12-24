<?php

namespace App\Console\Commands;

use App\Models\Booking;
use App\Models\Message;
use App\Models\Salon;
use App\Services\Messenger;
use App\Support\Platform;
use App\Support\Tenant;
use Illuminate\Console\Command;

/** Every minute. Does nothing while no automatic channel is on. */
class SendMessages extends Command
{
    protected $signature = 'salon:messages';

    protected $description = 'Sends what waits, and at six in the evening the reminders for tomorrow';

    public function handle(Messenger $messenger): int
    {
        if (collect(Platform::channels())->except('share')->every(fn (array $channel): bool => $channel['mode'] === 'off')) {
            return self::SUCCESS;
        }
        if (now()->hour >= 18 && now()->hour < 21) {
            foreach (Salon::where('is_demo', false)->lazyById() as $salon) {
                Tenant::for($salon, function () use ($messenger, $salon): void {
                    if ($salon->isRunning() && array_diff_key(Platform::allowed($salon), ['share' => 1]) !== []) {
                        Booking::with('items', 'customer')->where('status', 'confirmed')->whereDate('day', now()->addDay())->each(fn (Booking $booking) => $messenger->auto('reminder', $booking));
                    }
                });
            }
        }
        $messenger->deliver(Message::withoutGlobalScopes()->where('state', 'queued')->orderBy('created_at')->limit(50)->get());

        return self::SUCCESS;
    }
}
