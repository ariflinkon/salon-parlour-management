<?php

namespace App\Console\Commands;

use App\Exceptions\Refused;
use App\Models\Area;
use App\Models\Bill;
use App\Models\Booking;
use App\Models\Branch;
use App\Models\BridalPackage;
use App\Models\Cheque;
use App\Models\CommissionRate;
use App\Models\Customer;
use App\Models\Deposit;
use App\Models\ExpenseKind;
use App\Models\ExpensePlan;
use App\Models\Formula;
use App\Models\Leave;
use App\Models\Member;
use App\Models\Offer;
use App\Models\Paper;
use App\Models\Partner;
use App\Models\PatchTest;
use App\Models\PayTerm;
use App\Models\Place;
use App\Models\Plan;
use App\Models\Product;
use App\Models\ProductUse;
use App\Models\RecipeItem;
use App\Models\Rental;
use App\Models\RentalItem;
use App\Models\Salon;
use App\Models\Service;
use App\Models\Shift;
use App\Models\Supplier;
use App\Models\TargetPlan;
use App\Models\Token;
use App\Models\Waiting;
use App\Services\Accounts;
use App\Services\Billing;
use App\Services\Bookings;
use App\Services\Bridal;
use App\Services\Duty;
use App\Services\Materials;
use App\Services\Payroll;
use App\Services\Planner;
use App\Services\Purchasing;
use App\Services\Quality;
use App\Services\Queue;
use App\Services\Renting;
use App\Services\Setup;
use App\Services\Stock;
use App\Support\Tenant;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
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
        $this->shelf($kind);
        $customers = [];
        foreach (self::CUSTOMERS[$kind] as $n => $name) {
            $customers[] = Customer::create(['name' => $name, 'phone' => sprintf('0171100%04d', 101 + $n), 'gender' => $kind === 'ladies' ? 'female' : 'male']);
        }
        $this->wages($branch, $customers, $kind);
        $plans = $this->club($branch, $kind, $customers);
        // The bride's days are taken first; the rest of the week fills in around them.
        $kind === 'ladies' && $this->bridal($salon, $branch, $customers);
        for ($ago = (int) $this->option('days'); $ago >= -2; $ago--) {
            $day = now()->startOfDay()->subDays($ago);
            $this->day($branch, $day, $customers, $kind);
            $ago > 0 && $this->evening($branch, $day, $ago);
        }
        $this->sold($branch, $kind, $customers, $plans);
        $kind === 'ladies' && $this->second($customers);
        $this->today($branch, $customers);
        $this->staff($branch);
        $this->care($branch, $kind, $customers);
        $this->weeks($branch, $kind);
    }

    /** Seven weeks before that with people who gave no name, fuller towards the weekend, for the forecast to look back on. */
    private function weeks(Branch $branch, string $kind): void
    {
        [$services, $staff] = [Service::where('is_active', true)->where('work_min', '<=', 60)->get(), Member::where('takes_bookings', true)->pluck('id')->all()];
        $now = now()->format('Y-m-d H:i:s');
        // Nobody books everything on the same day: most call a few days before, some just walk in.
        foreach (Booking::get(['id', 'source', 'starts_at']) as $booking) {
            $made = $booking->source === 'walkin' ? $booking->starts_at : min(now()->subMinutes(mt_rand(20, 900)), $booking->starts_at->copy()->subHours(mt_rand(2, 110)));
            DB::table('bookings')->where('id', $booking->id)->update(['created_at' => $made->format('Y-m-d H:i:s')]);
        }
        for ($ago = (int) $this->option('days') + 1; $ago <= 56; $ago++) {
            $day = today()->subDays($ago);
            $usual = [5 => 17, 6 => 14, 4 => 13][$day->dayOfWeek] ?? 9;
            for ($n = mt_rand(-2, 2); $n < ($kind === 'ladies' ? $usual : $usual + 3); $n++) {
                [$service, $walkin] = [$services->random(), mt_rand(1, 3) === 1];
                // After work is when most have time.
                $start = $day->copy()->addMinutes(15 * (mt_rand(1, 5) > 2 ? mt_rand(62, 78) : mt_rand(40, 78)));
                $booking = Booking::create(['uuid' => (string) Str::uuid(), 'branch_id' => $branch->id, 'code' => strtolower(Str::random(12)), 'source' => $walkin ? 'walkin' : 'counter', 'status' => 'done', 'day' => $day->format('Y-m-d'), 'starts_at' => $start, 'ends_at' => $start->copy()->addMinutes($service->work_min + $service->wait_min + $service->finish_min)]);
                $booking->items()->create(['service_id' => $service->id, 'member_id' => $staff[mt_rand(0, count($staff) - 1)], 'name' => $service->name, 'starts_at' => $start, 'work_min' => $service->work_min, 'wait_min' => $service->wait_min, 'finish_min' => $service->finish_min]);
                DB::table('bookings')->where('id', $booking->id)->update(['created_at' => min($now, ($walkin ? $start : $start->copy()->subHours(mt_rand(2, 110)))->format('Y-m-d H:i:s'))]);
            }
        }
    }

    /** What is for sale in advance, the offers, the rent and who shares the business; and the people who have not come for long. @param list<Customer> $customers @return list<Plan> */
    private function club(Branch $branch, string $kind, array $customers): array
    {
        $ladies = $kind === 'ladies';
        $salon = Tenant::salon();
        $salon->update(['settings' => ['points' => ['on' => true, 'per' => 10000, 'refer' => 100, 'referred' => 50], 'topups' => [['from' => 500000, 'points' => 250], ['from' => 1000000, 'points' => 600]]] + $salon->settings]);
        $id = Service::pluck('id', 'name');
        [$facial, $hair, $colour] = $ladies ? ['গোল্ড ফেসিয়াল', 'চুল কাটা', 'রুট টাচ-আপ'] : ['ফেসিয়াল', 'চুল কাটা', 'চুলের কালার'];
        Service::whereKey($id[$colour])->update(['again_days' => 30, 'patch_test' => true]);
        Service::whereKey($id[$facial])->update(['again_days' => 28]);
        Service::whereKey($id[$hair])->update(['again_days' => $ladies ? 45 : 21]);
        $plans = [
            Plan::create(['kind' => 'pass', 'name' => $ladies ? '৫টি গোল্ড ফেসিয়াল' : '৫টি ফেসিয়াল', 'price' => $ladies ? 1000000 : 320000, 'days' => 180, 'items' => [['service_id' => $id[$facial], 'qty' => 5]], 'is_active' => true]),
            Plan::create(['kind' => 'member', 'name' => $ladies ? 'গোল্ড মেম্বার' : 'ক্লাসিক মেম্বার', 'price' => $ladies ? 200000 : 100000, 'days' => 365, 'discount' => 1000, 'products_too' => true, 'is_active' => true]),
        ];
        $rule = ['min_total' => 0, 'who' => 'all', 'is_active' => true];
        Offer::create(['name' => 'দুপুরের ছাড়', 'percent' => 1500, 'weekdays' => [0, 1, 2, 3, 4], 'from_min' => 720, 'to_min' => 960, 'service_ids' => [$id[$facial], $id[$hair]], 'is_online' => true] + $rule);
        Offer::create(['name' => 'জন্মদিনের শুভেচ্ছা', 'percent' => 2000, 'who' => 'birthday', 'is_online' => false] + $rule);
        Offer::create(['name' => 'প্রথমবারের ছাড়', 'amount' => 10000, 'min_total' => 100000, 'who' => 'new', 'is_online' => true] + $rule);
        $customers[2]->update(['birthday' => today()->addDays(2)->format('m-d')]);
        $customers[5]->update(['birthday' => today()->addDays(8)->format('m-d')]);

        // Before the first day of the history: visits long ago, and what is spent every month.
        $staff = Member::where('role', 'staff')->orderBy('sort')->pluck('id');
        foreach ($ladies ? [['জেসমিন আরা', 95, $facial], ['কানিজ ফাতেমা', 71, $colour], ['ইশরাত জাহান', 29, $colour], ['মৌসুমী রায়', 27, $facial]] : [['জসিম উদ্দিন', 88, $facial], ['হাসান মাহমুদ', 66, $colour], ['অমিত সরকার', 20, $hair], ['রুবেল হোসেন', 29, $colour]] as $n => [$name, $ago, $service]) {
            $customer = Customer::create(['name' => $name, 'phone' => sprintf('0171100%04d', 201 + $n), 'gender' => $ladies ? 'female' : 'male']);
            $price = Service::find($id[$service])->price;
            Carbon::setTestNow(today()->subDays($ago)->setTime(15, 20));
            app(Billing::class)->issue($branch, ['uuid' => (string) Str::uuid(), 'customer_id' => $customer->id, 'items' => [['service_id' => $id[$service], 'unit_price' => $price, 'staff' => [['member_id' => $staff[$n % 2]]]]], 'payments' => [['method' => 'cash', 'amount' => $price]]]);
            Carbon::setTestNow();
        }
        $accounts = app(Accounts::class);
        $kinds = ExpenseKind::orderBy('sort')->get()->keyBy('name');
        $month = today()->startOfMonth();
        foreach ([['দোকান ভাড়া', $ladies ? 3500000 : 1800000, 5, 4], ['বিদ্যুৎ বিল', null, 15, 12], ['ইন্টারনেট ও ফোন', 100000, 10, 9]] as [$name, $amount, $due, $day]) {
            $plan = ExpensePlan::create(['branch_id' => $branch->id, 'name' => $name, 'expense_kind_id' => $kinds[$name]->id, 'amount' => $amount, 'due_day' => $due, 'is_active' => true]);
            foreach ([$month->copy()->subMonth(), $month] as $of) {
                $paid = $of->copy()->addDays($day - 1);
                ($name !== 'ইন্টারনেট ও ফোন' || $of->lt($month)) && $paid->isPast() && $accounts->spend(['uuid' => (string) Str::uuid(), 'expense_plan_id' => $plan->id, 'method' => 'cash', 'amount' => $amount ?? ($ladies ? 684000 : 312000), 'day' => $paid->format('Y-m-d')]);
            }
        }
        foreach ([['অংশীদার ১', 6000], ['অংশীদার ২', 4000]] as $n => [, $share]) {
            $partner = Partner::create(['name' => $ladies ? ['সেলিনা পারভীন', 'ফেরদৌসী বেগম'][$n] : ['কামরুল হাসান', 'আব্দুল কাদের'][$n], 'share' => $share, 'is_active' => true]);
            $accounts->partner($partner, ['uuid' => (string) Str::uuid(), 'kind' => 'in', 'method' => 'bank', 'amount' => $share * 5000, 'note' => 'শুরুর মূলধন']);
        }
        // What is in the drawer when the counting begins.
        Carbon::setTestNow(today()->subDays((int) $this->option('days'))->setTime(9, 40));
        $accounts->close(['uuid' => (string) Str::uuid(), 'counted' => 500000]);
        Carbon::setTestNow();

        return $plans;
    }

    /** The drawer at the end of a day: counted, and most of it taken to the bank. */
    private function evening(Branch $branch, Carbon $day, int $ago): void
    {
        $accounts = app(Accounts::class);
        [$owner, $manager] = [Tenant::member(), Member::where('role', 'manager')->first()];
        Carbon::setTestNow($day->copy()->setTime(20, 25));
        Tenant::use(Tenant::salon(), $manager);
        $small = ExpenseKind::whereIn('name', ['চা-নাস্তা', 'পরিষ্কার ও লন্ড্রি', 'মেরামত'])->orderBy('sort')->get();
        $accounts->spend(['uuid' => (string) Str::uuid(), 'expense_kind_id' => $small[$ago % $small->count()]->id, 'method' => 'cash', 'amount' => 1000 * mt_rand(12, 60)]);
        $counted = max(0, Accounts::balance($branch->id) - ($ago === 3 ? 15000 : 0));
        $take = max(0, intdiv($counted - 500000, 100000) * 100000);
        $accounts->close(['uuid' => (string) Str::uuid(), 'counted' => $counted, 'note' => $ago === 3 ? 'একটি খরচ হয়তো লেখা হয়নি' : null] + ($take ? ['taken' => $take, 'taken_to' => 'bank'] : []));
        Tenant::use(Tenant::salon(), $owner);
        Carbon::setTestNow();
    }

    /** Packages, a membership, a gift card and money in advance; colour formulas and tests; cheques; and something the owner should hear about. @param list<Customer> $customers @param list<Plan> $plans */
    private function sold(Branch $branch, string $kind, array $customers, array $plans): void
    {
        $billing = app(Billing::class);
        $owner = Tenant::member();
        [$pass, $membership] = $plans;
        $staff = Member::where('role', 'staff')->orderBy('sort')->pluck('id');
        $facial = $pass->items[0]['service_id'];
        $sell = fn (Customer $c, array $what, int $amount, string $method, int $ago) => $billing->issue($branch, ['uuid' => (string) Str::uuid(), 'customer_id' => $c->id, 'issued_at' => now()->subDays($ago)->setTime(10, 5)->toIso8601String(), 'items' => [], 'sell' => [$what], 'payments' => [['method' => $method, 'amount' => $amount]]]);
        $sell($customers[0], ['plan_id' => $pass->id], $pass->price, 'bkash', 5);
        $sell($customers[1], ['plan_id' => $membership->id], $membership->price, 'cash', 6);
        $sell($customers[5], ['gift' => 200000, 'to_name' => $customers[8]->name, 'message' => 'জন্মদিনের অনেক শুভেচ্ছা'], 200000, 'nagad', 1);
        $item = $customers[0]->passes()->first()->items()->first();
        $billing->issue($branch, ['uuid' => (string) Str::uuid(), 'customer_id' => $customers[0]->id, 'issued_at' => now()->subDay()->setTime(12, 40)->toIso8601String(), 'items' => [['service_id' => $facial, 'pass_item_id' => $item->id, 'staff' => [['member_id' => $staff[1]]]]], 'payments' => []]);
        $billing->advance($customers[4], null, (string) Str::uuid(), 'bkash', 500000, 'CLP'.strtoupper(Str::random(7)));

        $colour = Service::where('patch_test', true)->first();
        foreach ([[3, '6.7 শেড ৪০ গ্রাম, 5.0 শেড ২০ গ্রাম, ২০ ভলিউম ডেভেলপার ৯০ মিলি, ৩৫ মিনিট', 'ok'], [6, '4.0 শেড ৬০ গ্রাম, ২০ ভলিউম ডেভেলপার ৯০ মিলি, ৩০ মিনিট', 'reaction']] as $n => [$who, $text, $result]) {
            Formula::create(['customer_id' => $customers[$who]->id, 'service_id' => $colour->id, 'day' => today()->subDays(34 + $n)->format('Y-m-d'), 'text' => $text, 'created_by' => $owner->id]);
            PatchTest::create(['customer_id' => $customers[$who]->id, 'what' => $colour->name, 'day' => today()->subDays(36 + $n)->format('Y-m-d'), 'result' => $result, 'note' => $n ? 'কানের পেছনে লাল হয়ে চুলকেছে' : null, 'created_by' => $owner->id]);
        }
        $customers[6]->update(['care' => ['allergy' => 'অ্যামোনিয়া আছে এমন রং', 'skin' => 'সংবেদনশীল ত্বক']]);

        $cheque = fn (array $row) => Cheque::create($row + ['uuid' => (string) Str::uuid(), 'branch_id' => $branch->id, 'created_by' => $owner->id]);
        $cheque(['way' => 'in', 'customer_id' => $customers[7]->id, 'bank' => 'ডাচ-বাংলা ব্যাংক', 'number' => '0045127', 'amount' => 300000, 'due_on' => today()->addDay()->format('Y-m-d')]);
        $cheque(['way' => 'out', 'supplier_id' => Supplier::orderByDesc('id')->value('id'), 'bank' => 'সিটি ব্যাংক', 'number' => '8812034', 'amount' => 500000, 'due_on' => today()->addDays(9)->format('Y-m-d')]);

        // The manager voids a bill: the owner is told.
        Tenant::use(Tenant::salon(), Member::where('role', 'manager')->first());
        $price = Service::find($facial)->price;
        $made = $billing->issue($branch, ['uuid' => (string) Str::uuid(), 'customer_id' => null, 'items' => [['service_id' => $facial, 'unit_price' => $price, 'staff' => [['member_id' => $staff[0]]]]], 'payments' => [['method' => 'cash', 'amount' => $price]]]);
        $billing->void($made, 'ভুল সার্ভিস লেখা হয়েছিল');
        Tenant::use(Tenant::salon(), $owner);
    }

    /** A second branch with its own chairs, two people and a few days of work. @param list<Customer> $customers */
    private function second(array $customers): void
    {
        $first = Tenant::branch();
        $first->update(['name' => 'ধানমন্ডি শাখা', 'address' => Tenant::salon()->address]);
        $branch = Branch::create(['name' => 'মিরপুর শাখা', 'address' => 'বাড়ি ৭, রোড ২, মিরপুর ১০, ঢাকা', 'phone' => '01700000003', 'hours' => $first->hours, 'sort' => 2]);
        foreach (['চেয়ার ১', 'চেয়ার ২'] as $n => $name) {
            Place::create(['branch_id' => $branch->id, 'name' => $name, 'kind' => 'chair', 'sort' => $n]);
        }
        Tenant::at($branch);
        $staff = [];
        foreach ([['শাহনাজ বেগম', 'senior'], ['বীথি রানী', 'junior']] as $n => [$name, $level]) {
            $staff[] = Member::create(['branch_id' => $branch->id, 'name' => $name, 'role' => 'staff', 'level' => $level, 'gender' => 'female', 'pin' => Hash::make('1234'), 'takes_bookings' => true, 'sort' => 20 + $n]);
        }
        $services = Service::whereIn('name', ['ভ্রু থ্রেডিং', 'ফেয়ার পলিশ', 'ম্যানিকিউর', 'পেডিকিউর', 'হিজাব সেটিং'])->get();
        for ($ago = 4; $ago >= 1; $ago--) {
            for ($n = 0; $n < 4; $n++) {
                $service = $services->random();
                app(Billing::class)->issue($branch, ['uuid' => (string) Str::uuid(), 'customer_id' => $customers[mt_rand(2, 11)]->id, 'issued_at' => today()->subDays($ago)->setTime(11 + 2 * $n, 20)->toIso8601String(), 'items' => [['service_id' => $service->id, 'unit_price' => $service->price, 'staff' => [['member_id' => $staff[$n % 2]->id]]]], 'payments' => [['method' => $n % 2 ? 'cash' : 'bkash', 'amount' => $service->price]]]);
            }
        }
        Tenant::at($first);
    }

    /** name, purpose, unit, pack, open days, warn below (units), selling price, packs bought, cost of them, expires in days, country */
    private const GOODS = [
        'ladies' => [
            ['হেয়ার সিরাম ৫০ মিলি', 'sale', 'piece', 1, null, 5, 65000, 14, 588000, 400, 'ভারত'], ['সালফেট-ফ্রি শ্যাম্পু', 'sale', 'piece', 1, null, 4, 85000, 9, 522000, 520, 'থাইল্যান্ড'], ['সানস্ক্রিন SPF 50', 'sale', 'piece', 1, null, 8, 95000, 6, 402000, 24, 'কোরিয়া'], ['নেইল পলিশ', 'sale', 'piece', 1, null, 6, 25000, 22, 330000, 700, 'চীন'],
            ['হেয়ার কালার, ন্যাচারাল ব্ল্যাক', 'work', 'g', 100, 60, 300, 0, 12, 600000, 480, 'ইতালি'], ['ডেভেলপার ২০ ভলিউম', 'work', 'ml', 1000, 180, 500, 0, 4, 220000, 420, 'ইতালি'], ['রিবন্ডিং ক্রিম', 'work', 'g', 500, 45, 500, 0, 5, 900000, 300, 'থাইল্যান্ড'], ['কেরাটিন লোশন', 'work', 'ml', 500, 90, 250, 0, 3, 960000, 26, 'ব্রাজিল'],
            ['গোল্ড ফেসিয়াল কিট', 'work', 'piece', 1, null, 4, 0, 14, 630000, 210, 'ভারত'], ['ক্লিনজিং ক্রিম', 'both', 'g', 200, 90, 400, 45000, 12, 300000, 350, 'বাংলাদেশ'], ['ওয়াক্স', 'work', 'g', 700, 120, 700, 0, 5, 240000, 600, 'বাংলাদেশ'], ['ম্যাসাজ অয়েল', 'work', 'ml', 500, 180, 500, 0, 4, 140000, 500, 'বাংলাদেশ'],
        ],
        'gents' => [
            ['হেয়ার জেল', 'both', 'g', 150, 180, 450, 35000, 18, 378000, 400, 'ভারত'], ['দাড়ির তেল', 'sale', 'piece', 1, null, 4, 45000, 11, 308000, 330, 'বাংলাদেশ'], ['আফটার শেভ', 'both', 'ml', 100, 365, 300, 40000, 12, 300000, 500, 'বাংলাদেশ'], ['শেভিং ফোম', 'work', 'g', 400, 120, 800, 0, 6, 150000, 25, 'তুরস্ক'], ['চুলের কালার, কালো', 'work', 'g', 60, 30, 240, 0, 22, 440000, 450, 'কোরিয়া'], ['ফেসিয়াল ক্রিম', 'work', 'g', 250, 90, 500, 0, 7, 315000, 280, 'ভারত'],
        ],
    ];

    /** service => product => units */
    private const RECIPES = [
        'ladies' => ['ফুল হেয়ার কালার' => ['হেয়ার কালার, ন্যাচারাল ব্ল্যাক' => ['' => 60, 'short' => 40, 'long' => 90, 'extra' => 120], 'ডেভেলপার ২০ ভলিউম' => ['' => 90, 'short' => 60, 'long' => 135, 'extra' => 180]], 'রুট টাচ-আপ' => ['হেয়ার কালার, ন্যাচারাল ব্ল্যাক' => ['' => 30], 'ডেভেলপার ২০ ভলিউম' => ['' => 45]],
            'রিবন্ডিং' => ['রিবন্ডিং ক্রিম' => ['' => 150, 'short' => 100, 'long' => 220, 'extra' => 300]], 'কেরাটিন ট্রিটমেন্ট' => ['কেরাটিন লোশন' => ['' => 80, 'short' => 50, 'long' => 120, 'extra' => 160]], 'গোল্ড ফেসিয়াল' => ['গোল্ড ফেসিয়াল কিট' => ['' => 1], 'ক্লিনজিং ক্রিম' => ['' => 15]],
            'ক্লিনজিং ফেসিয়াল' => ['ক্লিনজিং ক্রিম' => ['' => 25]], 'হাত ওয়াক্সিং' => ['ওয়াক্স' => ['' => 40]], 'পা ওয়াক্সিং' => ['ওয়াক্স' => ['' => 80]], 'তেল ম্যাসাজ' => ['ম্যাসাজ অয়েল' => ['' => 30]]],
        'gents' => ['শেভ' => ['শেভিং ফোম' => ['' => 12], 'আফটার শেভ' => ['' => 3]], 'চুলের কালার' => ['চুলের কালার, কালো' => ['' => 40]], 'দাড়ির কালার' => ['চুলের কালার, কালো' => ['' => 15]], 'ফেসিয়াল' => ['ফেসিয়াল ক্রিম' => ['' => 25]]],
    ];

    /** Suppliers, one big purchase before the first bill, and what every service takes. */
    private function shelf(string $kind): void
    {
        $suppliers = [
            Supplier::create(['name' => 'রূপসী ট্রেডার্স', 'phone' => '01700000011', 'address' => '৩৪ চকবাজার, ঢাকা', 'is_active' => true]),
            Supplier::create(['name' => 'নিউ কসমেটিকস কর্নার', 'phone' => '01700000012', 'address' => 'দোকান ১৮, নিউ মার্কেট, ঢাকা', 'is_active' => true]),
        ];
        $lines = [];
        foreach (self::GOODS[$kind] as $n => [$name, $purpose, $unit, $pack, $open, $min, $price, $packs, $cost, $days, $country]) {
            $product = Product::create(['name' => $name, 'price' => $price, 'purpose' => $purpose, 'unit' => $unit, 'pack' => $pack, 'open_days' => $open, 'min_qty' => $min * 1000, 'country' => $country, 'importer' => $n === 1 ? null : ($country === 'বাংলাদেশ' ? 'ডেমো কসমেটিকস লিমিটেড, গাজীপুর' : 'ডেমো ইমপোর্ট হাউস, ঢাকা'), 'approval' => $n % 3 === 0 ? 'DEMO-'.(1040 + $n) : null]);
            $lines[$purpose === 'sale' ? 0 : 1][] = ['product_id' => $product->id, 'packs' => $packs, 'cost' => $cost, 'code' => 'L'.(2600 + 7 * $n), 'expires_on' => today()->addDays($days)->format('Y-m-d')];
        }
        foreach ($lines as $n => $items) {
            $total = array_sum(array_column($items, 'cost'));
            app(Purchasing::class)->buy(['uuid' => (string) Str::uuid(), 'supplier_id' => $suppliers[$n]->id, 'day' => today()->subDays((int) $this->option('days') + 6 + $n)->format('Y-m-d'), 'invoice' => (string) (8120 + 31 * $n), 'extra' => $n ? 50000 : 0, 'note' => null, 'items' => $items,
                'paid' => ['method' => $n ? 'bank' : 'cash', 'amount' => $n ? intdiv($total, 200000) * 100000 : $total, 'trx' => null]]);
        }
        $products = Product::pluck('id', 'name');
        foreach (Service::whereIn('name', array_keys(self::RECIPES[$kind]))->get() as $service) {
            foreach (self::RECIPES[$kind][$service->name] as $name => $amounts) {
                foreach ($amounts as $length => $qty) {
                    RecipeItem::create(['service_id' => $service->id, 'product_id' => $products[$name], 'length' => $length, 'qty' => $qty * 1000]);
                }
            }
        }
    }

    /** What needs a look: something expired, a licence that runs out, too much colour, and things for rent. @param list<Customer> $customers */
    private function care(Branch $branch, string $kind, array $customers): void
    {
        $day = today()->format('Y-m-d');
        $old = Product::where('name', $kind === 'ladies' ? 'সানস্ক্রিন SPF 50' : 'দাড়ির তেল')->first();
        app(Stock::class)->receive($old, $branch->id, 2000, 90000, today()->subDays(20)->format('Y-m-d'), ['code' => 'K0911', 'expires_on' => today()->subDays(4)->format('Y-m-d')], 'in', 'আগে থেকে ছিল');
        Paper::create(['uuid' => (string) Str::uuid(), 'kind' => 'trade', 'number' => 'TRAD/DEMO/004512', 'expires_on' => today()->addDays(23)->format('Y-m-d')]);
        Paper::create(['uuid' => (string) Str::uuid(), 'kind' => 'fire', 'number' => 'FS-DEMO-771', 'expires_on' => today()->addMonths(7)->format('Y-m-d')]);
        $over = ProductUse::with('billItem.bill')->whereHas('product', fn ($q) => $q->where('unit', 'g'))->where('planned', '>=', 25000)->whereNotNull('bill_item_id')->orderByDesc('planned')->first();
        $over && app(Materials::class)->forBillItem($over->billItem, [['product_id' => $over->product_id, 'used' => intdiv($over->planned * 14, 10000) * 1000 + 5000, 'reason' => $kind === 'ladies' ? 'চুল খুব ঘন ছিল' : 'দুবার লাগাতে হয়েছে']]);
        if ($kind !== 'ladies') {
            return;
        }
        $things = [];
        foreach ([['jewellery', 'কুন্দন সেট, লাল', 'J-01', null, 250000, 500000, 2200000], ['jewellery', 'গোল্ড প্লেটেড টিকলি ও ঝুমকা', 'J-02', null, 100000, 200000, 800000], ['jewellery', 'মুক্তার সেট', 'J-03', null, 180000, 400000, 1500000], ['dress', 'মেরুন লেহেঙ্গা', 'D-01', 'M', 600000, 1000000, 3500000], ['dress', 'বউভাতের গাউন, আইভরি', 'D-02', 'L', 450000, 800000, 2600000]] as [$type, $name, $code, $size, $price, $deposit, $value]) {
            $things[] = RentalItem::create(['branch_id' => $branch->id, 'kind' => $type, 'name' => $name, 'code' => $code, 'size' => $size, 'price' => $price, 'deposit' => $deposit, 'value' => $value, 'is_active' => true]);
        }
        $rent = fn (int $customer, array $which, int $from, int $to): Rental => app(Renting::class)->book($customers[$customer], ['uuid' => (string) Str::uuid(), 'from_day' => today()->addDays($from)->format('Y-m-d'), 'to_day' => today()->addDays($to)->format('Y-m-d'), 'deposit' => array_sum(array_map(fn (int $n): int => $things[$n]->deposit, $which)),
            'items' => array_map(fn (int $n): array => ['rental_item_id' => $things[$n]->id, 'price' => $things[$n]->price], $which)]);
        $out = fn (Rental $r) => app(Renting::class)->handOut($r, ['payments' => [['method' => 'cash', 'amount' => $r->charge]], 'deposit' => ['method' => 'cash', 'amount' => $r->deposit]]);
        $out($rent(4, [2], -3, -1));
        $out($rent(6, [1, 4], -1, 1));
        $rent(7, [0, 3], 9, 11);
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
        $tip = $due === 0 && mt_rand(1, 5) === 1 ? 1000 * mt_rand(5, 20) : 0;
        app(Billing::class)->issue(Tenant::branch(), [
            'uuid' => (string) Str::uuid(), 'customer_id' => $booking->customer_id, 'booking_id' => $booking->id, 'discount' => $discount, 'discount_reason' => $discount ? 'নিয়মিত কাস্টমার' : null, 'issued_at' => $booking->ends_at->toIso8601String(),
            'items' => $booking->items->map(fn ($i): array => ['service_id' => $i->service_id, 'length' => $i->length, 'staff' => [['member_id' => $i->member_id]]])->all(),
            'tips' => $tip ? [['member_id' => $booking->items->first()->member_id, 'amount' => $tip]] : [],
            'payments' => [['method' => ['cash', 'cash', 'bkash', 'nagad', 'card'][mt_rand(0, 4)], 'amount' => $total - $discount - $due + $tip]],
        ]);
    }

    /** What everybody earns, before the first bill is made, and the month before, which is settled. */
    /** The bills of the month before, so that wages, profit and the shares of partners have something to stand on. @param Collection<int, Member> $staff @param list<Customer> $customers */
    private function before(Branch $branch, Carbon $month, Collection $staff, array $customers, string $kind): void
    {
        $services = Service::whereIn('name', $kind === 'ladies' ? ['পার্টি মেকআপ', 'গোল্ড ফেসিয়াল', 'হেয়ার স্পা', 'হাইড্রা ফেসিয়াল', 'রিবন্ডিং', 'ফুল হেয়ার কালার'] : ['ফেসিয়াল', 'চুল ও দাড়ি একসাথে', 'চুলের কালার', 'বডি ম্যাসাজ'])->orderBy('id')->get();
        for ($day = $month->copy(); $day->lt($month->copy()->addMonth()); $day->addDay()) {
            for ($n = 0; $n < ($kind === 'ladies' ? 3 : 6); $n++) {
                Carbon::setTestNow($day->copy()->setTime(11 + 2 * ($n % 5), 5 * mt_rand(0, 11)));
                $service = $services[mt_rand(0, $services->count() - 1)];
                app(Billing::class)->issue($branch, ['uuid' => (string) Str::uuid(), 'customer_id' => $customers[mt_rand(0, count($customers) - 1)]->id, 'items' => [['service_id' => $service->id, 'unit_price' => $service->price, 'staff' => [['member_id' => $staff[mt_rand(0, $staff->count() - 1)]->id]]]], 'payments' => [['method' => ['bkash', 'nagad', 'card'][mt_rand(0, 2)], 'amount' => $service->price]]]);
            }
        }
        Carbon::setTestNow();
    }

    /** @param list<Customer> $customers */
    private function wages(Branch $branch, array $customers, string $kind): void
    {
        $before = now()->startOfMonth()->subMonth();
        foreach ([['kind' => 'service', 'percent' => 1000], ['kind' => 'product', 'percent' => 500]] as $rate) {
            CommissionRate::create($rate + ['starts_on' => $before->format('Y-m-d')]);
        }
        $staff = Member::whereIn('role', ['manager', 'reception', 'staff'])->orderBy('sort')->get();
        // The most experienced of them has agreed on more.
        CommissionRate::create(['member_id' => $staff->firstWhere('role', 'staff')->id, 'kind' => 'service', 'percent' => 1500, 'starts_on' => $before->format('Y-m-d')]);
        TargetPlan::create(['starts_on' => now()->startOfMonth()->format('Y-m-d'), 'whole' => false, 'slabs' => [['from' => 1500000, 'percent' => 200], ['from' => 4000000, 'percent' => 400]]]);
        foreach ($staff as $member) {
            $salary = ['manager' => 2500000, 'reception' => 1500000][$member->role] ?? ['expert' => 1500000, 'senior' => 1200000, 'junior' => 800000][$member->level];
            PayTerm::create(['member_id' => $member->id, 'starts_on' => $before->format('Y-m-d'), 'salary' => $salary, 'overtime' => 8000, 'board' => $member->level === 'junior' ? 150000 : 0, 'cut_absent' => true]);
        }
        $this->before($branch, $before, $staff->where('role', 'staff')->values(), $customers, $kind);
        $payroll = app(Payroll::class);
        $clock = now();
        Carbon::setTestNow(now()->startOfMonth()->addHours(11));
        foreach ($staff as $member) {
            $slip = $payroll->approve($member, $before->format('Y-m'), (string) Str::uuid(), null);
            $payroll->pay($slip, ['uuid' => (string) Str::uuid(), 'method' => 'cash', 'amount' => $slip->net]);
        }
        Carbon::setTestNow($clock->copy()->subDays(min(4, $clock->day - 1)));
        $payroll->advance($staff->where('role', 'staff')->values()[1], ['uuid' => (string) Str::uuid(), 'method' => 'cash', 'amount' => 200000, 'note' => 'বাসা ভাড়া']);
        Carbon::setTestNow();
    }

    /** Attendance of the past days, shifts, a request for leave, and what customers said. */
    private function staff(Branch $branch): void
    {
        $people = Member::whereIn('role', ['manager', 'reception', 'staff'])->orderBy('sort')->get();
        $staff = $people->where('role', 'staff')->values();
        $duty = app(Duty::class);
        for ($ago = (int) $this->option('days'); $ago >= 0; $ago--) {
            $day = today()->subDays($ago);
            $open = Planner::open($branch, $day);
            foreach ($open ? $people : [] as $n => $member) {
                $in = $open['from'] + mt_rand(-10, 14);
                if ($day->copy()->addMinutes($in)->isFuture()) {
                    continue;
                }
                $status = $ago === 3 && $n === $people->count() - 1 ? 'absent' : 'present';
                $out = $ago === 0 ? null : $open['to'] + ($ago === 2 && $member->is($staff[0]) ? 75 : mt_rand(0, 10));
                $time = fn (int $m): string => sprintf('%02d:%02d', intdiv($m, 60) % 24, $m % 60);
                $duty->mark($member, $day, ['status' => $status, 'in' => $time($in), 'out' => $out === null ? null : $time($out)]);
            }
        }
        Shift::create(['name' => 'সকাল', 'from' => 600, 'to' => 960, 'is_active' => true]);
        Shift::create(['name' => 'বিকাল', 'from' => 840, 'to' => 1200, 'is_active' => true]);
        Leave::create(['member_id' => $staff[2]->id, 'from_day' => today()->addDays(6)->format('Y-m-d'), 'to_day' => today()->addDays(7)->format('Y-m-d'), 'kind' => 'casual', 'is_paid' => true, 'status' => 'asked', 'reason' => 'বোনের বিয়ে']);

        $quality = app(Quality::class);
        $said = [[5, 'কাজ খুব যত্ন করে করেছেন।'], [5, null], [4, null], [5, 'সময়মতো শেষ হয়েছে, ধন্যবাদ।'], [2, 'রঙটা যেমন চেয়েছিলাম তেমন হয়নি।'], [4, 'একটু অপেক্ষা করতে হয়েছে।'], [5, null], [4, null]];
        $bills = Bill::with('items.shares')->where('status', 'issued')->whereNotNull('customer_id')->orderByDesc('id')->get()->filter(fn (Bill $b): bool => $b->items->contains('kind', 'service'))->values();
        foreach ($said as $n => [$stars, $comment]) {
            $bill = $bills[$n * 3] ?? null;
            $bill && $quality->rate(Quality::ask($bill), $bill->items->where('kind', 'service')->mapWithKeys(fn ($i): array => [$i->id => $stars])->all(), $comment, 'online');
        }
        if ($poor = $bills[12] ?? null) {
            $item = $poor->items->firstWhere('kind', 'service');
            $by = $staff->first(fn (Member $m): bool => ! $item->shares->contains('member_id', $m->id));
            $quality->redo($item, ['uuid' => (string) Str::uuid(), 'member_id' => $by->id, 'day' => today()->format('Y-m-d'), 'reason' => 'কাস্টমার যেমন চেয়েছিলেন তেমন হয়নি', 'move' => true]);
        }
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
