<?php

namespace App\Console\Commands;

use App\Exceptions\Refused;
use App\Models\Area;
use App\Models\Booking;
use App\Models\Branch;
use App\Models\BridalPackage;
use App\Models\Customer;
use App\Models\Deposit;
use App\Models\Member;
use App\Models\Place;
use App\Models\Product;
use App\Models\Salon;
use App\Models\Service;
use App\Models\StockMove;
use App\Models\Token;
use App\Models\Waiting;
use App\Services\Billing;
use App\Services\Bookings;
use App\Services\Bridal;
use App\Services\Planner;
use App\Services\Queue;
use App\Services\Setup;
use App\Support\Tenant;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/** Two salons with made-up people, to look around in. Everything goes through the same services as real work. */
class Demo extends Command
{
    protected $signature = 'salon:demo {--days=7 : Days of history}';

    protected $description = 'Makes the demo of a ladies parlour and of a gents salon, if they are not there yet';

    private const PEOPLE = [
        'ladies' => [['নাসরিন আক্তার', 'manager', 'expert'], ['তানিয়া রহমান', 'reception', 'senior'], ['রুমা বেগম', 'staff', 'expert'], ['শিরিন সুলতানা', 'staff', 'senior'], ['মিতু দাস', 'staff', 'senior'], ['পপি আক্তার', 'staff', 'junior'], ['লিপি চাকমা', 'staff', 'junior']],
        'gents' => [['জাহিদ হাসান', 'manager', 'expert'], ['সোহেল রানা', 'staff', 'expert'], ['বিপ্লব শীল', 'staff', 'senior'], ['রাজু আহমেদ', 'staff', 'senior'], ['সুমন মিয়া', 'staff', 'junior']],
    ];

    private const CUSTOMERS = [
        'ladies' => ['ফারহানা ইসলাম', 'সাদিয়া জামান', 'নুসরাত জাহান', 'মাহমুদা খাতুন', 'তাসনিম আরা', 'রিফাত সুলতানা', 'শর্মিলা সাহা', 'জান্নাতুল ফেরদৌস', 'আফসানা মিমি', 'রোকসানা পারভীন', 'সুমাইয়া হক', 'অনন্যা বড়ুয়া'],
        'gents' => ['আরিফুল ইসলাম', 'মাহমুদ হাসান', 'সাকিব আহমেদ', 'তানভীর রহমান', 'ইমরান হোসেন', 'রাশেদ খান', 'প্রদীপ কুমার', 'নাঈম উদ্দিন', 'ফয়সাল কবির', 'শুভ্র দেব'],
    ];

    private const PRICES = ['চুল কাটা' => 500, 'ব্লো ড্রাই' => 600, 'চুল আয়রন' => 800, 'হেয়ার স্পা' => 1500, 'খোঁপা ও হেয়ারস্টাইল' => 1000, 'তেল ম্যাসাজ' => 400, 'ফুল হেয়ার কালার' => 3500, 'রুট টাচ-আপ' => 1500, 'হাইলাইট' => 4500, 'রিবন্ডিং' => 6500, 'কেরাটিন ট্রিটমেন্ট' => 7000,
        'মেহেদি প্যাক' => 700, 'ক্লিনজিং ফেসিয়াল' => 1200, 'গোল্ড ফেসিয়াল' => 2500, 'হাইড্রা ফেসিয়াল' => 3000, 'ফেয়ার পলিশ' => 900, 'ভ্রু থ্রেডিং' => 60, 'আপার লিপ' => 40, 'ফুল ফেস থ্রেডিং' => 250, 'হাত ওয়াক্সিং' => 500, 'পা ওয়াক্সিং' => 800, 'ম্যানিকিউর' => 700,
        'পেডিকিউর' => 900, 'নেইল এক্সটেনশন' => 2500, 'পার্টি মেকআপ' => 3000, 'হালকা মেকআপ' => 1500, 'শাড়ি পরানো' => 500, 'হিজাব সেটিং' => 400, 'মেহেদি পরানো' => 800, 'বাচ্চাদের চুল কাটা' => 200, 'চুল ধোয়া ও সেট' => 100, 'শেভ' => 100, 'দাড়ি ট্রিম ও শেপ' => 150,
        'চুল ও দাড়ি একসাথে' => 350, 'চুলের কালার' => 600, 'দাড়ির কালার' => 250, 'ফেসিয়াল' => 800, 'ফেস ওয়াশ ও স্ক্রাব' => 300, 'হেড ম্যাসাজ' => 150, 'বডি ম্যাসাজ' => 1000,
        'বিয়ের মেকআপ' => 15000, 'হলুদের মেকআপ' => 8000, 'আকদের মেকআপ' => 9000, 'বউভাতের মেকআপ' => 12000, 'ট্রায়াল মেকআপ' => 2000];

    public function handle(Setup $setup): int
    {
        mt_srand(7);                                                // the same demo every time
        foreach (['ladies' => ['রূপকথা বিউটি পার্লার', 'বাড়ি ১২, রোড ৫, ধানমন্ডি, ঢাকা', 'demo-parlour'], 'gents' => ['ক্লাসিক জেন্টস সেলুন', 'স্টেশন রোড, চট্টগ্রাম', 'demo-salon']] as $kind => [$name, $address, $slug]) {
            if (Salon::where('slug', $slug)->exists()) {
                $this->line("$name: আগে থেকেই আছে।");

                continue;
            }
            DB::transaction(function () use ($setup, $name, $kind, $address, $slug): void {
                $salon = $setup->open($name, $kind, ['id' => null, 'name' => $kind === 'ladies' ? 'সেলিনা পারভীন' : 'কামরুল হাসান', 'phone' => '01700000001'], ['address' => $address, 'is_demo' => true]);
                $salon->update(['slug' => $slug, 'settings' => ['wallets' => ['bkash' => '01700000001', 'nagad' => '01700000001', 'qr' => null], 'deposit' => 50000]]);
                Tenant::for($salon, fn () => $this->fill($salon, $kind));
            });
            $this->info("$name: তৈরি হয়েছে।");
        }

        return self::SUCCESS;
    }

    private function fill(Salon $salon, string $kind): void
    {
        $kind === 'ladies' && app(Setup::class)->services('artist');
        $branch = Tenant::branch();
        $owner = Member::firstOrFail();
        Tenant::use($salon, $owner);
        foreach (self::PEOPLE[$kind] as $n => [$name, $role, $level]) {
            Member::create(['branch_id' => $branch->id, 'name' => $name, 'role' => $role, 'level' => $level, 'gender' => $kind === 'ladies' ? 'female' : 'male', 'pin' => Hash::make('1234'), 'takes_bookings' => $role === 'staff', 'sort' => $n + 1]);
        }
        $kind === 'ladies' && Place::create(['branch_id' => $branch->id, 'name' => 'চেয়ার ৪', 'kind' => 'chair', 'sort' => 9]);
        foreach (Service::with('prices')->get() as $service) {
            $base = 100 * (self::PRICES[$service->name] ?? 500);
            $kind === 'gents' && $service->name === 'চুল কাটা' && $base = 25000;
            $service->update(['price' => $base]);
            foreach (in_array($service->price_by, ['length', 'both'], true) ? ['short' => 80, 'medium' => 100, 'long' => 130, 'extra' => 160] : ['' => 100] as $length => $a) {
                foreach (in_array($service->price_by, ['level', 'both'], true) ? ['junior' => 80, 'senior' => 100, 'expert' => 140] : ['' => 100] as $level => $b) {
                    $service->price_by !== 'one' && $service->prices()->create(['length' => $length, 'level' => $level, 'price' => intdiv(intdiv($base * $a * $b, 10000), 1000) * 1000]);
                }
            }
        }
        foreach ($kind === 'ladies' ? [['হেয়ার সিরাম ৫০ মিলি', 65000, 14], ['সালফেট-ফ্রি শ্যাম্পু', 85000, 9], ['সানস্ক্রিন SPF 50', 95000, 6], ['নেইল পলিশ', 25000, 22]] : [['হেয়ার জেল', 35000, 18], ['দাড়ির তেল', 45000, 11], ['আফটার শেভ', 40000, 7]] as [$name, $price, $stock]) {
            $product = Product::create(['name' => $name, 'price' => $price]);
            StockMove::create(['branch_id' => $branch->id, 'product_id' => $product->id, 'qty' => $stock * 1000, 'kind' => 'in', 'note' => 'শুরুর স্টক', 'created_by' => $owner->id]);
        }
        $customers = [];
        foreach (self::CUSTOMERS[$kind] as $n => $name) {
            $customers[] = Customer::create(['name' => $name, 'phone' => sprintf('0171100%04d', 101 + $n), 'gender' => $kind === 'ladies' ? 'female' : 'male']);
        }
        // The bride's days are taken first; the rest of the week fills in around them.
        $kind === 'ladies' && $this->bridal($salon, $branch, $customers);
        for ($ago = (int) $this->option('days'); $ago >= -2; $ago--) {
            $this->day($branch, now()->startOfDay()->subDays($ago), $customers, $kind);
        }
        $this->today($branch, $customers);
    }

    /** @param list<Customer> $customers */
    private function day(Branch $branch, Carbon $day, array $customers, string $kind): void
    {
        $services = Service::with('prices')->where('is_active', true)->get();
        $wanted = $kind === 'ladies' ? 13 : 16;
        for ($n = 0; $n < ($day->isAfter(today()) ? intdiv($wanted, 2) : $wanted); $n++) {
            $start = $day->copy()->addMinutes(600 + 15 * mt_rand(0, 38));
            $chosen = $services->random(mt_rand(1, 10) > 7 ? 2 : 1, false)->values();
            $plan = (new Planner($branch, $day))->plan($start, $chosen->map(fn (Service $s): array => ['service' => $s])->all());
            if ($plan === null) {
                continue;
            }
            $customer = $customers[mt_rand(0, count($customers) - 1)];
            $booking = app(Bookings::class)->create(['branch' => $branch, 'customer' => $customer, 'source' => 'counter', 'status' => 'confirmed', 'start' => $start],
                $chosen->map(fn (Service $s): array => ['service_id' => $s->id] + (in_array($s->price_by, ['length', 'both'], true) ? ['length' => ['short', 'medium', 'long'][mt_rand(0, 2)]] : []))->all());
            if ($booking->ends_at->isPast()) {
                mt_rand(1, 14) === 1 ? app(Bookings::class)->to($booking, 'no_show') : $this->bill($booking->load('items'), $start);
            } elseif ($start->isPast()) {
                app(Bookings::class)->to($booking, 'serving');
            }
        }
    }

    private function bill(Booking $booking, Carbon $at): void
    {
        $total = $booking->items->sum('price');
        $discount = mt_rand(1, 6) === 1 ? intdiv($total, 1000) * 100 : 0;
        $due = mt_rand(1, 15) === 1 ? intdiv($total, 2) : 0;
        app(Billing::class)->issue(Tenant::branch(), [
            'uuid' => (string) Str::uuid(), 'customer_id' => $booking->customer_id, 'booking_id' => $booking->id, 'discount' => $discount, 'discount_reason' => $discount ? 'নিয়মিত কাস্টমার' : null, 'issued_at' => $booking->ends_at->toIso8601String(),
            'items' => $booking->items->map(fn ($i): array => ['service_id' => $i->service_id, 'length' => $i->length, 'staff' => [['member_id' => $i->member_id]]])->all(),
            'payments' => [['method' => ['cash', 'cash', 'bkash', 'nagad', 'card'][mt_rand(0, 4)], 'amount' => $total - $discount - $due]],
        ]);
    }

    /** A bride who has booked, one who is still thinking, and a visit at a home today. @param list<Customer> $customers */
    private function bridal(Salon $salon, Branch $branch, array $customers): void
    {
        $salon->update(['settings' => ['home_contact' => ['name' => 'নাসরিন আক্তার', 'phone' => '01700000002']] + $salon->settings]);
        $areas = [];
        foreach ([['ধানমন্ডি', 30000, 15], ['মোহাম্মদপুর', 50000, 30], ['উত্তরা', 120000, 75]] as [$name, $charge, $minutes]) {
            $areas[] = Area::create(['name' => $name, 'charge' => $charge, 'travel_min' => $minutes]);
        }
        $services = Service::with('prices')->get()->keyBy('name');
        $id = fn (string $name): int => $services[$name]->id;
        $package = BridalPackage::create(['name' => 'পূর্ণ ব্রাইডাল', 'items' => [
            ['event' => 'trial', 'service_id' => $id('ট্রায়াল মেকআপ'), 'for_whom' => null, 'price' => 100000],
            ['event' => 'holud', 'service_id' => $id('হলুদের মেকআপ'), 'for_whom' => null, 'price' => 700000],
            ['event' => 'wedding', 'service_id' => $id('বিয়ের মেকআপ'), 'for_whom' => null, 'price' => 1400000],
            ['event' => 'reception', 'service_id' => $id('বউভাতের মেকআপ'), 'for_whom' => null, 'price' => 1100000],
        ]]);
        $staff = Member::where('role', 'staff')->orderBy('sort')->pluck('id');
        $line = fn (string $name, int $price, int $who, ?string $whom = null): array => ['service_id' => $id($name), 'price' => $price, 'member_id' => $staff[$who], 'for_whom' => $whom];
        $bridal = app(Bridal::class);
        $file = fn (int $customer, array $events, int $discount, array $dues, ?int $package = null) => $bridal->save(null, ['uuid' => (string) Str::uuid(), 'customer_id' => $customers[$customer]->id, 'package_id' => $package, 'discount' => $discount,
            'terms' => $salon->setting('bridal_terms'), 'valid_until' => today()->addDays(7)->format('Y-m-d'), 'events' => $events, 'dues' => $dues]);

        $holud = today()->addDays(9)->setTime(14, 0);
        $booked = $file(7, [
            ['kind' => 'holud', 'starts_at' => $holud, 'ready_at' => $holud->copy()->setTime(17, 0), 'at_home' => true, 'area_id' => $areas[1]->id, 'address' => 'বাড়ি ২১, তাজমহল রোড, মোহাম্মদপুর', 'charge' => 50000, 'items' => [$line('হলুদের মেকআপ', 700000, 0), $line('শাড়ি পরানো', 50000, 1)]],
            ['kind' => 'wedding', 'starts_at' => $holud->copy()->addDay()->setTime(13, 0), 'ready_at' => $holud->copy()->addDay()->setTime(19, 30), 'note' => 'লাল বেনারসি, সোনালি ওড়না', 'items' => [$line('বিয়ের মেকআপ', 1400000, 0), $line('খোঁপা ও হেয়ারস্টাইল', 100000, 1), $line('পার্টি মেকআপ', 300000, 2, 'মা'), $line('পার্টি মেকআপ', 300000, 2, 'বোন')]],
        ], 100000, [['day' => today()->format('Y-m-d'), 'amount' => 1000000], ['day' => today()->addDays(5)->format('Y-m-d'), 'amount' => 500000], ['day' => $holud->copy()->addDay()->format('Y-m-d'), 'amount' => 1300000]], $package->id);
        $bridal->accept($booked, $customers[7]->name, 'counter');
        $bridal->book($booked);
        $bridal->pay($booked, (string) Str::uuid(), 'bkash', 1000000, 'CLN'.strtoupper(Str::random(7)));
        $booked->checks()->limit(2)->update(['member_id' => $staff[0]]);

        $wedding = today()->addDays(30)->setTime(15, 0);
        $file(8, [['kind' => 'wedding', 'starts_at' => $wedding, 'ready_at' => $wedding->copy()->setTime(18, 30), 'items' => [$line('বিয়ের মেকআপ', 1500000, 0), $line('হিজাব সেটিং', 40000, 1)]]], 0, [['day' => today()->format('Y-m-d'), 'amount' => 600000], ['day' => $wedding->format('Y-m-d'), 'amount' => 940000]]);

        foreach ([today()->setTime(16, 0), today()->addDays(2)->setTime(11, 0)] as $n => $start) {
            try {
                app(Bookings::class)->create(['branch' => $branch, 'customer' => $customers[9 + $n], 'source' => 'counter', 'status' => 'confirmed', 'start' => $start, 'home' => ['area_id' => $areas[$n]->id, 'address' => ['ফ্ল্যাট ৪বি, রোড ৮, ধানমন্ডি', 'বাড়ি ৭, নূরজাহান রোড, মোহাম্মদপুর'][$n], 'contact' => null, 'travel_min' => $areas[$n]->travel_min, 'charge' => $areas[$n]->charge]],
                    [['service_id' => $id('পার্টি মেকআপ'), 'member_id' => $staff[2]]]);
            } catch (Refused) {
                // Made late in the evening, today is over. The demo goes without this visit.
            }
        }
    }

    /** What waits for an answer now. @param list<Customer> $customers */
    private function today(Branch $branch, array $customers): void
    {
        $services = Service::where('is_active', true)->where('work_min', '<=', 45)->get();
        foreach ([1, 2] as $n) {
            for ($hour = 11; $hour < 19; $hour++) {
                $start = today()->addDays($n)->setTime($hour, 0);
                $service = $services->random();
                if ((new Planner($branch, $start))->plan($start, [['service' => $service]]) === null) {
                    continue;
                }
                $booking = app(Bookings::class)->create(['branch' => $branch, 'customer' => $customers[$n], 'source' => 'online', 'status' => 'requested', 'start' => $start, 'note' => $n === 1 ? 'একটু তাড়াতাড়ি শেষ হলে ভালো হয়' : null], [['service_id' => $service->id]]);
                $n === 1 && Deposit::create(['booking_id' => $booking->id, 'method' => 'bkash', 'trx' => 'CLO'.strtoupper(Str::random(7)), 'amount' => 50000]);
                break;
            }
        }
        foreach (['রেহানা', 'কবিতা', 'মুনিয়া'] as $n => $name) {
            app(Queue::class)->add($branch, (string) Str::uuid(), ['name' => Tenant::salon()->kind === 'gents' ? ['হাবিব', 'রনি', 'শফিক'][$n] : $name, 'services' => [['id' => $services->random()->id, 'length' => '']]]);
        }
        Waiting::create(['branch_id' => $branch->id, 'customer_id' => $customers[3]->id, 'services' => [$services->first()->id], 'day' => today()->addDay()->format('Y-m-d'), 'from_min' => 960, 'to_min' => 1200]);
        Token::query()->update(['created_at' => now()->subMinutes(12)]);
    }
}
