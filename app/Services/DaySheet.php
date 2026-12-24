<?php

namespace App\Services;

use App\Http\Middleware\Pays;
use App\Models\Bill;
use App\Models\BillItem;
use App\Models\Booking;
use App\Models\LedgerLine;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\Token;
use App\Support\Tenant;
use Illuminate\Support\Carbon;

/** What a day brought: money by method, income, debts and bookings. */
class DaySheet
{
    /** @return array<string, mixed> */
    public static function of(Carbon $day, bool $people): array
    {
        $branch = Tenant::branch()->id;
        $money = Payment::where('branch_id', $branch)->whereDate('day', $day)->whereNotIn('method', array_keys(Journal::STORED))->groupBy('method', 'kind')->selectRaw('method, kind, sum(amount) as total')->get();
        $ledger = LedgerLine::where('branch_id', $branch)->whereDate('day', $day)->groupBy('account')->selectRaw('account, sum(amount) as total')->pluck('total', 'account')->map(fn ($n): int => (int) $n);
        $bills = Bill::where('branch_id', $branch)->whereDate('day', $day)->get(['id', 'status', 'total', 'discount', 'tips']);
        $sheet = [
            'day' => $day->format('Y-m-d'),
            'methods' => $money->groupBy('method')->map(fn ($rows, $method): array => ['method' => $method, 'in' => (int) $rows->where('total', '>', 0)->sum('total'), 'out' => (int) $rows->where('total', '<', 0)->sum('total'), 'net' => (int) $rows->sum('total')])->sortByDesc('net')->values(),
            'received' => (int) $money->sum('total'), 'advances' => (int) $money->where('kind', 'advance')->sum('total'), 'dues' => (int) $money->where('kind', 'due')->sum('total'), 'tips' => (int) $money->where('kind', 'tip')->sum('total'),
            'returned' => -(int) $money->whereIn('kind', ['refund', 'void'])->sum('total'),
            'income' => ['service' => -($ledger['service_income'] ?? 0), 'product' => -($ledger['product_income'] ?? 0), 'other' => -($ledger['other_income'] ?? 0), 'club' => -($ledger['club_income'] ?? 0), 'discount' => $ledger['discounts'] ?? 0, 'refund' => $ledger['refunds'] ?? 0, 'vat' => $ledger['vat_inside'] ?? 0],
            // What customers owe more, and what the salon owes them more, than before this day.
            'new_due' => $ledger['receivable'] ?? 0, 'advance_change' => -($ledger['advances'] ?? 0),
            // Paid for packages, memberships and gift cards and not served yet, and the VAT that belongs to the government.
            'prepaid' => -($ledger['passes'] ?? 0) - ($ledger['memberships'] ?? 0) - ($ledger['gifts'] ?? 0), 'vat' => -($ledger['vat_payable'] ?? 0),
            'bills' => $bills->where('status', 'issued')->count(), 'voids' => $bills->where('status', 'void')->count(),
            'bookings' => Booking::where('branch_id', $branch)->whereDate('day', $day)->groupBy('status')->selectRaw('status, count(*) as n')->pluck('n', 'status'),
            // Money that has nothing to do with a bill: deposits for things on rent, and for the owner and the manager suppliers and wages.
            'more' => LedgerLine::where('branch_id', $branch)->whereDate('day', $day)->whereIn('account', Journal::MONEY)->whereIn('ref_type', $people ? ['rental', 'supplier', 'expense', 'transfer', 'closing', 'partner', ...(Pays::may() ? ['slip', 'staff'] : [])] : ['rental', 'expense'])->groupBy('ref_type', 'account')->selectRaw('ref_type as kind, account as method, sum(amount) as amount')->toBase()->get()->map(fn ($r): array => ['kind' => $r->kind, 'method' => $r->method, 'amount' => (int) $r->amount])->filter(fn (array $r): bool => $r['amount'] !== 0)->values(),
            'tokens' => Token::where('branch_id', $branch)->whereDate('day', $day)->count(),
        ];
        $sheet['income']['net'] = $sheet['income']['service'] + $sheet['income']['product'] + $sheet['income']['other'] + $sheet['income']['club'] - $sheet['income']['discount'] - $sheet['income']['refund'] - $sheet['income']['vat'];
        if ($people) {
            $issued = $bills->where('status', 'issued')->modelKeys();
            $back = Refund::whereIn('bill_id', $issued)->groupBy('bill_item_id')->selectRaw('bill_item_id, sum(amount) as total')->pluck('total', 'bill_item_id');
            $by = [];
            foreach (BillItem::with('shares.member')->whereIn('bill_id', $issued)->get() as $item) {
                foreach ($item->shares as $share) {
                    $by[$share->member_id] ??= ['member_id' => $share->member_id, 'name' => $share->member->name, 'count' => 0, 'amount' => 0];
                    $by[$share->member_id]['count']++;
                    $by[$share->member_id]['amount'] += intdiv(($item->total - (int) ($back[$item->id] ?? 0)) * $share->share, 10000);
                }
            }
            $sheet['people'] = collect($by)->sortByDesc('amount')->values();
        }

        return $sheet;
    }
}
