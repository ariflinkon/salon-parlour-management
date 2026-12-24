<?php

namespace App\Services;

use App\Exceptions\Refused;
use App\Models\Branch;
use App\Models\Container;
use App\Models\Product;
use App\Models\StockBatch;
use App\Models\StockMove;
use App\Models\StockTransfer;
use App\Support\Audits;
use App\Support\Counter;
use App\Support\Tenant;
use App\Support\Texts;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What is on the shelf, by batch. What expires first goes out first, and nothing that has expired is sold or used.
 * Quantities are thousandths of a unit (piece, gram, millilitre). Every move carries the cost of what it moves, so what is left of a
 * batch is always worth what was paid for it less what has gone.
 */
class Stock
{
    /** Where the cost goes when something leaves the shelf. */
    private const ACCOUNTS = ['sale' => 'cost_of_goods', 'return' => 'cost_of_goods', 'void' => 'cost_of_goods', 'use' => 'materials', 'unuse' => 'materials', 'waste' => 'stock_loss', 'adjust' => 'stock_diff', 'in' => 'capital', 'move' => 'between'];

    /** Something comes in. With a purchase the journal is written there. @param array{code?: ?string, expires_on?: ?string, purchase_id?: ?int} $batch */
    public function receive(Product $product, int $branch, int $qty, int $cost, string $day, array $batch = [], string $kind = 'in', ?string $note = null): StockBatch
    {
        return DB::transaction(function () use ($product, $branch, $qty, $cost, $day, $batch, $kind, $note): StockBatch {
            self::lock($product);
            $row = StockBatch::create($batch + ['branch_id' => $branch, 'product_id' => $product->id]);
            $this->move($product, $branch, $row->id, null, $qty, $cost, $kind, 'batch', $row->id, $note);
            isset($batch['purchase_id']) || $this->post($branch, $day, $product, $kind, $cost);
            $this->settle($product, $branch, $row, $qty, $cost, $day);

            return $row;
        }, 4);
    }

    /**
     * Something goes out. Sold are whole packs; used is what is open first, and the next pack is opened when that is empty.
     *
     * @return int what it cost
     */
    public function take(Product $product, int $branch, int $qty, string $kind, string $type, int $id, string $day, ?string $note = null): int
    {
        self::lock($product);
        $opens = $kind === 'use' && self::opens($product);
        // A count finds what is really there, whether it is still good or not.
        $good = fn (?Carbon $until): bool => $kind === 'adjust' || $until === null || $until->format('Y-m-d') >= $day;
        [$rest, $spent, $old] = [$qty, 0, null];
        foreach ($this->sources($product, $branch) as $source) {
            if ($rest <= 0) {
                break;
            }
            if ($source['container'] && $kind === 'sale') {
                continue;
            }
            if (! $good($source['until'])) {
                $old ??= $source['until'];

                continue;
            }
            while ($rest > 0 && $source['left'] > 0) {
                $container = $source['container'];
                if ($opens && ! $container && $source['batch']) {
                    $container = $this->open($product, $source['batch'], $day, $source['left']);
                    if (! $good($container->use_by)) {               // good for no day at all after opening
                        break;
                    }
                }
                $part = min($rest, $source['left'], $container && ! $source['container'] ? $container->size : $source['left']);
                $spent += $cost = $this->worth($source['batch']?->id, $part);
                $this->move($product, $branch, $source['batch']?->id, $container?->id, -$part, -$cost, $kind, $type, $id, $note);
                $container && $this->closeIfEmpty($container, $day);
                $rest -= $part;
                $source['left'] -= $part;
            }
        }
        if ($rest > 0 && $old !== null) {
            $date = Texts::digits($old->format('d/m/Y'));
            throw new Refused('EXPIRED', "\"{$product->name}\"-এর মেয়াদ $date তারিখে শেষ হয়েছে। এটি বিক্রি বা ব্যবহার করা যাবে না। স্টকের পাতা থেকে বাদ দিন অথবা নতুন চালান তুলুন।", "\"{$product->name}\" expired on {$old->format('d/m/Y')}. It cannot be sold or used. Take it off the shelf on the stock page, or enter a new delivery.", 409, ['product_id' => $product->id]);
        }
        // The delivery was not entered yet. Work does not stop; the cost follows when it is.
        $rest > 0 && $this->move($product, $branch, null, null, -$rest, 0, $kind, $type, $id, $note);
        $this->post($branch, $day, $product, $kind, -$spent);

        return $spent;
    }

    /** Puts back what this reference had taken, to the batches it came from. @return int what it had cost */
    public function putBack(Product $product, int $branch, int $qty, string $kind, string $type, int $id, string $day): int
    {
        self::lock($product);
        $back = 0;
        $rows = StockMove::where(['ref_type' => $type, 'ref_id' => $id, 'product_id' => $product->id, 'branch_id' => $branch])->groupBy('batch_id', 'container_id')->selectRaw('batch_id, container_id, sum(qty) as qty, sum(cost) as cost, max(id) as last')->toBase()->get()->sortByDesc('last');
        foreach ($rows as $row) {
            [$out, $cost] = [-(int) $row->qty, -(int) $row->cost];
            $part = min($qty, $out);
            if ($part > 0) {
                $worth = self::share($cost, $part, $out);
                $this->move($product, $branch, $row->batch_id, $row->container_id, $part, $worth, $kind, $type, $id);
                $row->container_id && Container::whereKey($row->container_id)->update(['finished_on' => null]);
                [$qty, $back] = [$qty - $part, $back + $worth];
            }
        }
        $this->post($branch, $day, $product, $kind, $back);

        return $back;
    }

    /** Sealed packs go to another branch, with what they cost and the day they expire. */
    public function transfer(StockBatch $batch, Branch $to, int $qty, string $uuid, ?string $note): StockTransfer
    {
        return DB::transaction(function () use ($batch, $to, $qty, $uuid, $note): StockTransfer {
            if ($same = StockTransfer::where('uuid', $uuid)->first()) {
                return $same;
            }
            self::lock($batch->product);
            $left = $this->sources($batch->product, $batch->branch_id)->first(fn (array $s): bool => $s['batch']?->id === $batch->id && $s['container'] === null)['left'] ?? 0;
            if ($qty > $left || $to->id === $batch->branch_id) {
                throw new Refused('TOO_MUCH', 'এত পরিমাণ নেই। আছে '.$batch->product->amount($left).'।', 'There is not that much. There are '.$batch->product->amount($left, false).'.');
            }
            [$cost, $day] = [$this->worth($batch->id, $qty), today()->format('Y-m-d')];
            $row = StockTransfer::create(['uuid' => $uuid, 'from_branch' => $batch->branch_id, 'to_branch' => $to->id, 'product_id' => $batch->product_id, 'batch_id' => $batch->id, 'qty' => $qty, 'cost' => $cost, 'note' => $note, 'created_by' => Tenant::member()?->id]);
            $this->move($batch->product, $batch->branch_id, $batch->id, null, -$qty, -$cost, 'move', 'transfer', $row->id, $note);
            $this->post($batch->branch_id, $day, $batch->product, 'move', -$cost);
            $this->receive($batch->product, $to->id, $qty, $cost, $day, ['code' => $batch->code, 'expires_on' => $batch->expires_on], 'move', $note);
            Audits::note('stock.transfer', $batch->product->name, ['qty' => $batch->product->amount($qty), 'to' => $to->name]);

            return $row;
        }, 4);
    }

    /** Throws away, or gives out, from one batch or one open pack. */
    public function waste(StockBatch $batch, ?Container $container, int $qty, string $note, string $day, bool $post = true): int
    {
        return DB::transaction(function () use ($batch, $container, $qty, $note, $day, $post): int {
            self::lock($batch->product);
            $left = $this->sources($batch->product, $batch->branch_id)->first(fn (array $s): bool => $s['batch']?->id === $batch->id && $s['container']?->id === $container?->id)['left'] ?? 0;
            if ($qty > $left) {
                throw new Refused('TOO_MUCH', 'এত পরিমাণ নেই। আছে '.$batch->product->amount($left).'।', 'There is not that much. There are '.$batch->product->amount($left, false).'.');
            }
            $cost = $this->worth($batch->id, $qty);
            $this->move($batch->product, $batch->branch_id, $batch->id, $container?->id, -$qty, -$cost, 'waste', 'batch', $batch->id, $note);
            $container && $this->closeIfEmpty($container, $day);
            $post && $this->post($batch->branch_id, $day, $batch->product, 'waste', -$cost);
            Audits::note('stock.waste', $batch->product->name, ['qty' => $batch->product->amount($qty), 'why' => $note, 'cost' => $cost]);

            return $cost;
        }, 4);
    }

    /** Somebody counted. What is missing or too much is written down as a difference. */
    public function count(Product $product, int $branch, int $counted, string $note, string $day): void
    {
        DB::transaction(function () use ($product, $branch, $counted, $note, $day): void {
            self::lock($product);
            $sums = StockMove::where(['product_id' => $product->id, 'branch_id' => $branch])->selectRaw('coalesce(sum(qty), 0) as qty')->toBase()->first();
            $diff = $counted - (int) $sums->qty;
            if ($diff < 0) {
                $this->take($product, $branch, -$diff, 'adjust', 'count', $product->id, $day, $note);
            } elseif ($diff > 0) {
                // Sold before it was entered: that hole closes first, the rest is found goods at the last price.
                $hole = min($diff, max(0, -$this->loose($product, $branch)));
                $hole > 0 && $this->move($product, $branch, null, null, $hole, 0, 'adjust', 'count', $product->id, $note);
                $last = StockMove::where('product_id', $product->id)->whereIn('kind', ['in'])->where('qty', '>', 0)->where('cost', '>', 0)->orderByDesc('id')->first();
                $diff > $hole && $this->receive($product, $branch, $diff - $hole, $last ? self::share($last->cost, $diff - $hole, $last->qty) : 0, $day, [], 'adjust', $note);
            }
            $diff !== 0 && Audits::note('stock.count', $product->name, ['diff' => $product->amount($diff), 'why' => $note]);
        }, 4);
    }

    // ------------------------------------------------------------------ open packs

    public static function opens(Product $product): bool
    {
        return $product->unit !== 'piece' || $product->open_days !== null;
    }

    public function open(Product $product, StockBatch $batch, string $day, ?int $sealed = null): Container
    {
        self::lock($product);
        $sealed ??= $this->sources($product, $batch->branch_id)->first(fn (array $s): bool => $s['batch']?->id === $batch->id && $s['container'] === null)['left'] ?? 0;
        if ($sealed <= 0) {
            throw new Refused('EMPTY', 'এই ব্যাচে না খোলা কিছু নেই।', 'Nothing unopened is left in this batch.');
        }
        if ($batch->expires_on && $batch->expires_on->format('Y-m-d') < $day) {
            throw new Refused('EXPIRED', "\"{$product->name}\"-এর মেয়াদ শেষ, খোলা যাবে না।", "\"{$product->name}\" has expired and cannot be opened.", 409);
        }
        $after = $product->open_days === null ? null : Carbon::parse($day)->addDays($product->open_days);
        $use = collect([$after, $batch->expires_on])->filter()->sort()->first();

        return Container::create(['branch_id' => $batch->branch_id, 'product_id' => $product->id, 'batch_id' => $batch->id, 'number' => Counter::next('container'), 'size' => min($product->pack * 1000, $sealed), 'opened_on' => $day, 'use_by' => $use?->format('Y-m-d'),
            'opened_by' => Tenant::member()?->id]);
    }

    /** The pack is empty although the numbers say otherwise, or what is left is thrown away. */
    public function finish(Container $container, bool $thrown, string $day): void
    {
        DB::transaction(function () use ($container, $thrown, $day): void {
            self::lock($container->product);
            $left = self::left($container);
            if ($left > 0 && $thrown) {
                $this->waste($container->batch, $container, $left, 'expired', $day);
            } elseif ($left > 0) {
                $cost = $this->worth($container->batch_id, $left);
                $this->move($container->product, $container->branch_id, $container->batch_id, $container->id, -$left, -$cost, 'adjust', 'count', $container->product_id, 'প্যাক শেষ');
                $this->post($container->branch_id, $day, $container->product, 'adjust', -$cost);
            }
            $container->update(['finished_on' => $day]);
        }, 4);
    }

    public static function left(Container $container): int
    {
        return $container->size + (int) $container->moves()->sum('qty');
    }

    // ------------------------------------------------------------------ what is there

    /**
     * Everything a product can be taken from, in the order it is taken: open packs, then batches, what expires first before the rest.
     *
     * @return Collection<int, array{batch: ?StockBatch, container: ?Container, left: int, until: ?Carbon}>
     */
    public function sources(Product $product, int $branch): Collection
    {
        return self::all($branch, $product->id)[$product->id] ?? collect();
    }

    /** The same for every product at once. @return Collection<int, Collection<int, array{batch: ?StockBatch, container: ?Container, left: int, until: ?Carbon, worth: int}>> */
    public static function all(int $branch, ?int $product = null): Collection
    {
        $sums = StockMove::where('branch_id', $branch)->when($product, fn ($q) => $q->where('product_id', $product))->groupBy('product_id', 'batch_id')->selectRaw('product_id, batch_id, sum(qty) as qty, sum(cost) as cost')->toBase()->get();
        $open = Container::where('branch_id', $branch)->whereNull('finished_on')->when($product, fn ($q) => $q->where('product_id', $product))->withSum('moves as moved', 'qty')->get()->groupBy('batch_id');
        $batches = StockBatch::whereIn('id', $sums->where('qty', '!=', 0)->pluck('batch_id')->filter())->get()->keyBy('id');

        return $sums->groupBy('product_id')->map(function (Collection $rows) use ($open, $batches): Collection {
            $all = collect();
            foreach ($rows as $row) {
                [$sealed, $worth] = [(int) $row->qty, (int) $row->cost];
                if ($sealed <= 0) {
                    continue;
                }
                $batch = $row->batch_id ? $batches[$row->batch_id] : null;
                [$whole, $rest] = [$sealed, $worth];
                foreach ($batch ? $open[$batch->id] ?? [] : [] as $container) {
                    $left = min($sealed, $container->size + (int) $container->moved);
                    $part = self::share($worth, $left, $whole);
                    $left > 0 && $all->push(['batch' => $batch, 'container' => $container, 'left' => $left, 'until' => $container->use_by, 'worth' => $part]);
                    [$sealed, $rest] = [$sealed - $left, $rest - $part];
                }
                $sealed > 0 && $all->push(['batch' => $batch, 'container' => null, 'left' => $sealed, 'until' => $batch?->expires_on, 'worth' => $rest]);
            }

            return $all->sortBy(fn (array $s): array => [$s['container'] ? 0 : 1, $s['until']?->format('Y-m-d') ?? '9999', $s['batch']->id ?? 0])->values();
        });
    }

    // ------------------------------------------------------------------ inside

    private static function lock(Product $product): void
    {
        Product::whereKey($product->id)->lockForUpdate()->first(['id']);
    }

    /** A part of an amount of money, rounded half up. */
    public static function share(int $cost, int $part, int $whole): int
    {
        return $whole === 0 || $part === $whole ? $cost : intdiv($cost * $part * 2 + $whole, 2 * $whole);
    }

    /** What so much of a batch is worth now. The last of it takes what is left of the cost. */
    private function worth(?int $batch, int $qty): int
    {
        if ($batch === null) {
            return 0;
        }
        $sum = StockMove::where('batch_id', $batch)->selectRaw('sum(qty) as qty, sum(cost) as cost')->toBase()->first();

        return self::share((int) $sum->cost, $qty, (int) $sum->qty);
    }

    /** What went out before it was entered, as a minus. */
    private function loose(Product $product, int $branch): int
    {
        return (int) StockMove::where(['product_id' => $product->id, 'branch_id' => $branch])->whereNull('batch_id')->sum('qty');
    }

    /** What was sold or used before the delivery was entered is taken from it now, with its cost. */
    private function settle(Product $product, int $branch, StockBatch $batch, int $qty, int $cost, string $day): void
    {
        $part = min($qty, max(0, -$this->loose($product, $branch)));
        if ($part <= 0) {
            return;
        }
        $worth = self::share($cost, $part, $qty);
        $this->move($product, $branch, null, null, $part, 0, 'settle', 'batch', $batch->id);
        $this->move($product, $branch, $batch->id, null, -$part, -$worth, 'settle', 'batch', $batch->id);
        $this->post($branch, $day, $product, $product->purpose === 'work' ? 'use' : 'sale', -$worth);
    }

    private function closeIfEmpty(Container $container, string $day): void
    {
        self::left($container) <= 0 && $container->update(['finished_on' => $day]);
    }

    private function move(Product $product, int $branch, ?int $batch, ?int $container, int $qty, int $cost, string $kind, string $type, int $id, ?string $note = null): void
    {
        StockMove::create(['branch_id' => $branch, 'product_id' => $product->id, 'batch_id' => $batch, 'container_id' => $container, 'qty' => $qty, 'cost' => $cost, 'kind' => $kind, 'ref_type' => $type, 'ref_id' => $id, 'note' => $note, 'created_by' => Tenant::member()?->id]);
    }

    /** @param int $change of the worth of the shelf */
    private function post(int $branch, string $day, Product $product, string $kind, int $change): void
    {
        Journal::post($branch, $day, 'stock', $product->id, ['stock' => $change, self::ACCOUNTS[$kind] => -$change]);
    }
}
