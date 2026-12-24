<?php

namespace App\Console\Commands;

use App\Services\Hub;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/** Run after every deploy, and whenever something seems wrong. It only reads. */
class Check extends Command
{
    protected $signature = 'salon:check';

    protected $description = 'Looks whether the server, the locks and the accounts are in order';

    public function handle(Hub $hub): int
    {
        $locks = DB::getDriverName() === 'sqlite'
            ? DB::table('sqlite_master')->where('type', 'trigger')->where('name', 'like', '%_no_%')->count()
            : DB::table('information_schema.triggers')->where('trigger_schema', DB::getDatabaseName())->where('trigger_name', 'like', '%_no_%')->count();
        $askew = DB::table('ledger')->select('journal')->groupBy('journal')->havingRaw('SUM(amount) <> 0')->get()->count();
        $loose = DB::table('busy_slots')->leftJoin('booking_items', 'booking_items.id', '=', 'busy_slots.booking_item_id')->leftJoin('bookings', 'bookings.id', '=', 'booking_items.booking_id')
            ->whereNotNull('busy_slots.booking_item_id')->whereIn('bookings.status', ['requested', 'cancelled', 'no_show'])->distinct()->count('bookings.id');

        $wrong = 0;
        foreach ([
            ['APP_KEY is set', filled(config('app.key')), 'Run: php artisan key:generate'],
            ['Errors are not shown to visitors', ! config('app.debug') || app()->environment('local', 'testing'), 'Set APP_DEBUG=false in .env'],
            ['The secret of the shop is set', $hub->ready(), 'Set the same SALON_TOOL_SECRET in both .env files. Nobody can sign in as owner without it'],
            ['The demo is closed', ! config('salon.demo'), 'SALON_DEMO=true opens demo salons to everybody. Right only on a demo server'],
            ['storage/ can be written', is_writable(storage_path('app')) && is_writable(storage_path('logs')), 'Give the web server the right to write in storage/'],
            ['The app is built', File::exists(public_path('build/manifest.json')), 'Run: npm ci && npm run build in ui/'],
            ['The database locks the ledgers', $locks >= 12, "$locks of 12 triggers are there. The host may refuse triggers; the app itself still refuses every change"],
            ['Every journal adds up to zero', $askew === 0, "$askew journals do not. Do not repair by hand; ask the developer"],
            ['No time is held by a closed booking', $loose === 0, "$loose bookings still hold time"],
        ] as [$what, $good, $help]) {
            $good ? $this->components->twoColumnDetail($what, '<fg=green>OK</>') : $this->components->twoColumnDetail($what, '<fg=red>LOOK</>');
            $good || $this->line("    $help");
            $wrong += $good ? 0 : 1;
        }

        return $wrong === 0 ? self::SUCCESS : self::FAILURE;
    }
}
