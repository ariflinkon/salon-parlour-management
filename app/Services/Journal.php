<?php

namespace App\Services;

use App\Models\LedgerLine;
use Illuminate\Support\Str;
use LogicException;

/**
 * The double-entry ledger. Plus is debit, minus is credit, and one journal always adds up to zero.
 * Money received before the service stands under `advances`, a debt, and becomes income only with the bill.
 */
class Journal
{
    /** Where money can be. The name of a payment method is the name of its account. */
    public const MONEY = ['cash', 'bkash', 'nagad', 'rocket', 'card', 'bank'];

    public const INCOME = ['service_income', 'product_income', 'other_income', 'club_income', 'discounts', 'refunds', 'vat_inside'];

    /** Paid earlier: no money comes in when a bill is settled with these. */
    public const STORED = ['advance' => 'advances', 'pass' => 'passes', 'gift' => 'gifts'];

    /** @param array<string, int> $lines account => poisha */
    public static function post(int $branch, string $day, string $type, int $id, array $lines): void
    {
        $lines = array_filter($lines);
        if (array_sum($lines) !== 0) {
            throw new LogicException('The journal does not add up to zero.');
        }
        $journal = (string) Str::uuid();
        foreach ($lines as $account => $amount) {
            LedgerLine::create(['branch_id' => $branch, 'journal' => $journal, 'day' => $day, 'account' => $account, 'amount' => $amount, 'ref_type' => $type, 'ref_id' => $id]);
        }
    }
}
