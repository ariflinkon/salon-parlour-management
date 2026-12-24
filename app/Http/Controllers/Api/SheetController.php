<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\Refused;
use App\Http\Controllers\Controller;
use App\Models\Bill;
use App\Models\BillItem;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\PointMove;
use App\Models\Product;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\StockMove;
use App\Services\Stock;
use App\Support\Audits;
use App\Support\Phone;
use App\Support\Sheet;
use App\Support\Tenant;
use App\Support\Texts;
use Generator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Excel: the data of the salon out of it, and customers, services and products into it. Only for the owner. */
class SheetController extends Controller
{
    private const OUT = ['customers' => 'কাস্টমার', 'bills' => 'বিল', 'lines' => 'বিলের লাইন', 'services' => 'সার্ভিস', 'stock' => 'স্টক', 'expenses' => 'খরচ'];

    /** What a column may be called, in Bangla first: that one stands in the template. */
    private const IN = [
        'customers' => ['name' => ['নাম', 'name', 'customer name'], 'phone' => ['মোবাইল', 'phone', 'mobile', 'ফোন', 'মোবাইল নম্বর'], 'birthday' => ['জন্মদিন', 'birthday', 'date of birth'], 'gender' => ['নারী/পুরুষ', 'gender'], 'note' => ['নোট', 'note']],
        'services' => ['category' => ['ক্যাটাগরি', 'category'], 'name' => ['সার্ভিস', 'service', 'নাম', 'name'], 'minutes' => ['মিনিট', 'minutes', 'সময়'], 'price' => ['দাম', 'price']],
        'products' => ['name' => ['পণ্য', 'product', 'নাম', 'name'], 'purpose' => ['কাজ', 'purpose'], 'unit' => ['একক', 'unit'], 'pack' => ['প্যাকে কত', 'pack'], 'price' => ['বিক্রয় মূল্য', 'price', 'দাম'], 'barcode' => ['বারকোড', 'barcode'], 'packs' => ['স্টকে কত প্যাক', 'packs', 'stock'], 'cost' => ['প্রতি প্যাকের কেনা দাম', 'cost'], 'expires_on' => ['মেয়াদ', 'expiry']],
    ];

    private const SAMPLE = [
        'customers' => ['নাসরিন আক্তার', '01712345678', '15-08', 'নারী', 'সংবেদনশীল ত্বক'], 'services' => ['চুল কাটা ও স্টাইল', 'লেয়ার কাট', '45', '800'], 'products' => ['হেয়ার সিরাম', 'বিক্রি', 'ml', '100', '650', '', '12', '420', '2027-06-30'],
    ];

    /** These stay as they were typed; in the others Bangla digits count as digits. */
    private const WORDS = ['name' => 1, 'note' => 1, 'category' => 1];

    public function __construct(private readonly Stock $stock) {}

    // ------------------------------------------------------------------ out

    public function export(Request $request, string $what): BinaryFileResponse
    {
        $data = $request->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d|after_or_equal:from']);
        abort_unless($what === 'all' || isset(self::OUT[$what]), 404);
        [$from, $to] = [$data['from'] ?? '2000-01-01', $data['to'] ?? today()->format('Y-m-d')];
        $sheets = [];
        foreach ($what === 'all' ? array_keys(self::OUT) : [$what] as $one) {
            $sheets[self::OUT[$one]] = $this->{$one}($from, $to);
        }
        $file = tempnam(sys_get_temp_dir(), 'export');
        Sheet::write($file, $sheets);
        Audits::note('data.export', $what, array_filter($data));

        return response()->download($file, "$what-".today()->format('Y-m-d').'.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Cache-Control' => 'private, no-store'])->deleteFileAfterSend();
    }

    /** @return array{0: list<string>, 1: Generator} */
    private function customers(string $from, string $to): array
    {
        return [['নাম', 'মোবাইল', 'জন্মদিন', 'কতবার এসেছেন', 'মোট বিল', 'শেষ আসা', 'অগ্রিম জমা', 'পয়েন্ট', 'নোট'], (function (): Generator {
            $points = PointMove::groupBy('customer_id')->selectRaw('customer_id, sum(points) as n')->pluck('n', 'customer_id');
            foreach (Customer::withCount(['bills as visits' => fn ($q) => $q->where('status', 'issued')])->withSum(['bills as spent' => fn ($q) => $q->where('status', 'issued')], 'total')->withMax(['bills as last' => fn ($q) => $q->where('status', 'issued')], 'day')->lazyById(300) as $c) {
                yield [$c->name, $c->phone, $c->birthday ? implode('-', array_reverse(explode('-', $c->birthday))) : null, (int) $c->visits, self::money((int) $c->spent), $c->last ? substr((string) $c->last, 0, 10) : null, self::money($c->advance()), (int) ($points[$c->id] ?? 0), $c->note];
            }
        })()];
    }

    private function bills(string $from, string $to): array
    {
        return [['বিল নং', 'তারিখ', 'শাখা', 'কাস্টমার', 'মোবাইল', 'ছাড়', 'VAT', 'মোট', 'টিপস', 'বকেয়া', 'অবস্থা'], (function () use ($from, $to): Generator {
            $branches = Branch::pluck('name', 'id');
            foreach (Bill::with('customer', 'payments', 'refunds')->whereDate('day', '>=', $from)->whereDate('day', '<=', $to)->lazyById(300) as $b) {
                yield [$b->number, $b->day->format('Y-m-d'), $branches[$b->branch_id], $b->customer?->name, $b->customer?->phone, self::money($b->discount), self::money((int) $b->vat), self::money($b->total), self::money($b->tips), self::money($b->status === 'void' ? 0 : $b->due()), $b->status === 'void' ? 'বাতিল' : 'ঠিক আছে'];
            }
        })()];
    }

    private function lines(string $from, string $to): array
    {
        return [['বিল নং', 'তারিখ', 'সার্ভিস বা পণ্য', 'পরিমাণ', 'দাম', 'ছাড়', 'মোট', 'স্টাফ'], (function () use ($from, $to): Generator {
            foreach (BillItem::with('shares.member', 'bill')->whereHas('bill', fn ($q) => $q->where('status', 'issued')->whereDate('day', '>=', $from)->whereDate('day', '<=', $to))->lazyById(300) as $i) {
                yield [$i->bill->number, $i->bill->day->format('Y-m-d'), $i->name, $i->qty, self::money($i->unit_price), self::money($i->discount), self::money($i->total), $i->shares->pluck('member.name')->implode(', ')];
            }
        })()];
    }

    private function services(string $from, string $to): array
    {
        return [['ক্যাটাগরি', 'সার্ভিস', 'মিনিট', 'দাম', 'চালু'], (function (): Generator {
            $categories = ServiceCategory::pluck('name', 'id');
            foreach (Service::with('prices')->orderBy('sort')->get() as $s) {
                [$low] = $s->priceRange() ?? [null];
                yield [$categories[$s->service_category_id] ?? '', $s->name, $s->minutes(), $low === null ? null : self::money($low), $s->is_active ? 'হ্যাঁ' : 'না'];
            }
        })()];
    }

    private function stock(string $from, string $to): array
    {
        return [['শাখা', 'পণ্য', 'বারকোড', 'পরিমাণ', 'একক', 'কেনা মূল্য', 'বিক্রয় মূল্য'], (function (): Generator {
            $products = Product::get()->keyBy('id');
            $branches = Branch::pluck('name', 'id');
            foreach (StockMove::groupBy('branch_id', 'product_id')->selectRaw('branch_id, product_id, sum(qty) as qty, sum(cost) as cost')->orderBy('branch_id')->toBase()->get() as $r) {
                $p = $products[$r->product_id];
                yield [$branches[$r->branch_id], $p->name, $p->barcode, (string) ((int) $r->qty / 1000), $p->unit === 'piece' ? 'pcs' : $p->unit, self::money((int) $r->cost), self::money($p->price)];
            }
        })()];
    }

    private function expenses(string $from, string $to): array
    {
        return [['তারিখ', 'শাখা', 'খাত', 'কাকে', 'পেমেন্ট', 'টাকা', 'নোট', 'লিখেছেন'], (function () use ($from, $to): Generator {
            $branches = Branch::pluck('name', 'id');
            foreach (Expense::with('kind', 'maker')->whereDate('day', '>=', $from)->whereDate('day', '<=', $to)->lazyById(300) as $e) {
                yield [$e->day->format('Y-m-d'), $branches[$e->branch_id], $e->is_vat ? 'VAT জমা' : $e->kind?->name, $e->to_name, $e->method, self::money($e->amount), $e->note, $e->maker?->name];
            }
        })()];
    }

    private static function money(int $poisha): float
    {
        return $poisha / 100;
    }

    // ------------------------------------------------------------------ in

    public function template(string $what): BinaryFileResponse
    {
        abort_unless(isset(self::IN[$what]), 404);
        $file = tempnam(sys_get_temp_dir(), 'template');
        Sheet::write($file, [self::OUT[$what] ?? 'পণ্য' => [array_column(self::IN[$what], 0), [self::SAMPLE[$what]]]]);

        return response()->download($file, "$what-template.xlsx")->deleteFileAfterSend();
    }

    /** First only a look: what would be added and what not, and why. With `save` it is written. */
    public function import(Request $request, string $what): JsonResponse
    {
        abort_unless(isset(self::IN[$what]), 404);
        $data = $request->validate(['file' => 'required|file|max:5120', 'save' => 'nullable|boolean']);
        $rows = Sheet::read($request->file('file')->getRealPath());
        $head = array_map(fn (string $t): string => mb_strtolower(trim($t)), array_shift($rows) ?? []);
        $columns = array_filter(array_map(function (array $names) use ($head): ?int {
            foreach ($names as $name) {
                if (($at = array_search(mb_strtolower($name), $head, true)) !== false) {
                    return $at;
                }
            }

            return null;
        }, self::IN[$what]), fn (?int $at): bool => $at !== null);
        if (! isset($columns['name']) || $rows === []) {
            throw new Refused('HEADING', 'প্রথম লাইনে কলামের নাম পাওয়া যায়নি। নমুনা ফাইলটি নামিয়ে সেটিতে লিখুন।', 'The first line has no column names. Download the sample file and write into that.');
        }
        [$good, $bad, $seen] = [[], [], []];
        $kept = match ($what) {
            'customers' => array_fill_keys(Customer::whereNotNull('phone')->pluck('phone')->all(), true),
            'services' => array_fill_keys(Service::pluck('name')->map(fn (string $n): string => mb_strtolower($n))->all(), true), 'products' => array_fill_keys(Product::pluck('name')->map(fn (string $n): string => mb_strtolower($n))->all(), true),
        };
        foreach ($rows as $n => $cells) {
            $row = array_map(fn (int $at): string => $cells[$at] ?? '', $columns);
            $row = array_map(Texts::latin(...), array_diff_key($row, self::WORDS)) + $row;
            [$row, $why] = match ($what) {
                'customers' => self::customer($row), 'services' => self::service($row), 'products' => self::product($row)
            };
            $key = $what === 'customers' ? ($row['phone'] ?? null) : mb_strtolower($row['name'] ?? '');
            $why ??= $key && isset($kept[$key]) ? ['আগে থেকেই আছে', 'is already there'] : ($key && isset($seen[$key]) ? ['ফাইলে দুইবার আছে', 'is twice in the file'] : null);
            $key && $seen[$key] = true;
            $why ? $bad[] = ['line' => $n + 2, 'name' => $row['name'] ?? '', 'why' => $why[0], 'why_en' => $why[1]] : $good[] = $row;
        }
        if ($request->boolean('save') && $good !== []) {
            DB::transaction(fn () => array_walk($good, fn (array $row) => $this->{'add'.ucfirst($what)}($row)));
            Audits::note('data.import', $what, ['added' => count($good), 'left_out' => count($bad)]);
        }

        return response()->json(['saved' => $request->boolean('save'), 'good' => count($good), 'bad' => array_slice($bad, 0, 200), 'bad_count' => count($bad), 'sample' => array_slice($good, 0, 5)]);
    }

    /** @return array{0: array<string, mixed>, 1: ?array{0: string, 1: string}} */
    private static function customer(array $row): array
    {
        $typed = $row['phone'] ?? '';
        // Excel drops the zero at the front of a number.
        $row['phone'] = $typed === '' ? null : Phone::clean(preg_match('/^1[3-9]\d{8}$/', $typed) ? "0$typed" : $typed);
        $birthday = $row['birthday'] ?? '';
        $row['birthday'] = self::birthday($birthday);
        $row['gender'] = match (mb_strtolower($row['gender'] ?? '')) {
            'নারী', 'female', 'f', 'মহিলা' => 'female', 'পুরুষ', 'male', 'm' => 'male', default => null,
        };

        return [$row, match (true) {
            $row['name'] === '' => ['নাম নেই', 'has no name'], $typed !== '' && $row['phone'] === null => ['মোবাইল নম্বর ঠিক নেই', 'the phone number is wrong'], $birthday !== '' && $row['birthday'] === null => ['জন্মদিন ঠিক নেই (দিন-মাস লিখুন)', 'the birthday is wrong (write day-month)'], default => null,
        }];
    }

    /** Day and month, a whole date, or the number Excel keeps for a date. */
    private static function birthday(string $text): ?string
    {
        $date = match (true) {
            (bool) preg_match('/^(\d{1,2})[-\/.](\d{1,2})([-\/.]\d{2,4})?$/', $text, $m) => [(int) $m[2], (int) $m[1]],
            (bool) preg_match('/^\d{4}-(\d{1,2})-(\d{1,2})/', $text, $m) => [(int) $m[1], (int) $m[2]],
            (bool) preg_match('/^\d{4,5}(\.0+)?$/', $text) => array_map(intval(...), explode('-', Carbon::parse('1899-12-30')->addDays((int) $text)->format('n-j'))),
            default => null,
        };

        return $date && checkdate($date[0], $date[1], 2024) ? sprintf('%02d-%02d', ...$date) : null;
    }

    private static function service(array $row): array
    {
        [$minutes, $price] = [$row['minutes'] ?? '', $row['price'] ?? ''];
        $row['minutes'] = $minutes === '' ? 30 : (int) (5 * ceil((int) $minutes / 5));
        $row['price'] = self::poisha($price);

        return [$row, match (true) {
            $row['name'] === '' => ['নাম নেই', 'has no name'], $row['minutes'] < 5 || $row['minutes'] > 600 => ['মিনিট ৫ থেকে ৬০০-এর মধ্যে হবে', 'the minutes must be 5 to 600'], $price !== '' && $row['price'] === null => ['দাম ঠিক নেই', 'the price is wrong'], default => null,
        }];
    }

    private static function product(array $row): array
    {
        $texts = $row;
        $row['purpose'] = match (mb_strtolower($row['purpose'] ?? '')) {
            '', 'বিক্রি', 'sale' => 'sale', 'কাজে ব্যবহার', 'ব্যবহার', 'work' => 'work', 'দুটোই', 'both' => 'both', default => null,
        };
        $row['unit'] = match (mb_strtolower($row['unit'] ?? '')) {
            '', 'pcs', 'piece', 'পিস', 'টি' => 'piece', 'g', 'গ্রাম', 'gm' => 'g', 'ml', 'মিলি', 'মি.লি.' => 'ml', default => null,
        };
        $row['pack'] = ($row['pack'] ?? '') === '' ? 1 : (int) $row['pack'];
        $row['price'] = self::poisha($row['price'] ?? '');
        $row['cost'] = self::poisha($row['cost'] ?? '') ?? 0;
        $row['packs'] = (int) ($row['packs'] ?? 0);
        $row['barcode'] = ($row['barcode'] ?? '') ?: null;
        $day = $row['expires_on'] ?? '';
        $row['expires_on'] = match (true) {
            (bool) preg_match('/^\d{4}-\d{2}-\d{2}/', $day) => substr($day, 0, 10), (bool) preg_match('/^\d{5}(\.0+)?$/', $day) => Carbon::parse('1899-12-30')->addDays((int) $day)->format('Y-m-d'), default => null,
        };

        return [$row, match (true) {
            $row['name'] === '' => ['নাম নেই', 'has no name'], $row['purpose'] === null => ['কাজ: বিক্রি, ব্যবহার বা দুটোই লিখুন', 'purpose: write sale, work or both'], $row['unit'] === null => ['একক: pcs, g বা ml লিখুন', 'unit: write pcs, g or ml'], $row['pack'] < 1 || $row['pack'] > 100000 => ['প্যাকের পরিমাণ ঠিক নেই', 'the size of the pack is wrong'],
            ($texts['price'] ?? '') !== '' && $row['price'] === null => ['দাম ঠিক নেই', 'the price is wrong'], $row['packs'] < 0 || $row['packs'] > 100000 => ['স্টকের সংখ্যা ঠিক নেই', 'the stock is wrong'], $day !== '' && $row['expires_on'] === null => ['মেয়াদ ঠিক নেই (২০২৭-০৬-৩০ এভাবে লিখুন)', 'the expiry is wrong (write it like 2027-06-30)'], default => null,
        }];
    }

    private static function poisha(string $text): ?int
    {
        $text = str_replace([',', '৳', ' '], '', $text);

        return is_numeric($text) && $text >= 0 && $text <= 10000000 ? (int) round((float) $text * 100) : null;
    }

    private function addCustomers(array $row): void
    {
        Customer::create(['name' => mb_substr($row['name'], 0, 120), 'phone' => $row['phone'], 'birthday' => $row['birthday'], 'gender' => $row['gender'], 'note' => mb_substr($row['note'] ?? '', 0, 500) ?: null]);
    }

    private function addServices(array $row): void
    {
        $category = ServiceCategory::firstOrCreate(['name' => mb_substr(($row['category'] ?? '') ?: 'অন্যান্য', 0, 80)], ['sort' => 1 + (int) ServiceCategory::max('sort')]);
        Service::create(['service_category_id' => $category->id, 'name' => mb_substr($row['name'], 0, 120), 'work_min' => $row['minutes'], 'price' => $row['price'], 'place' => 'chair', 'sort' => 1 + (int) Service::where('service_category_id', $category->id)->max('sort')]);
    }

    private function addProducts(array $row): void
    {
        $product = Product::create(['name' => mb_substr($row['name'], 0, 120), 'barcode' => $row['barcode'], 'price' => $row['price'] ?? 0, 'purpose' => $row['purpose'], 'unit' => $row['unit'], 'pack' => $row['pack']]);
        $row['packs'] > 0 && $this->stock->receive($product, Tenant::branch()->id, 1000 * $product->pack * $row['packs'], $row['cost'] * $row['packs'], today()->format('Y-m-d'), ['expires_on' => $row['expires_on']]);
    }
}
