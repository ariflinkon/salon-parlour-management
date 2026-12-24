<?php

use App\Support\Defaults;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/** Phase 5: the books of the salon. Counting the cash, expenses, cheques and the partners. */
return new class extends Migration
{
    private const LOCKED = ['expenses', 'closings', 'partner_moves', 'transfers'];

    public function up(): void
    {
        Schema::create('expense_kinds', function (Blueprint $t) {
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->string('name', 80);
            $t->string('name_en', 80)->nullable();
            $t->boolean('is_active')->default(true);
            $t->unsignedInteger('sort')->default(0);
            $t->timestamps();
        });
        Schema::create('expense_plans', function (Blueprint $t) {   // rent, electricity: what comes every month
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('branch_id')->constrained();
            $t->foreignId('expense_kind_id')->constrained();
            $t->string('name', 120);
            $t->unsignedBigInteger('amount')->nullable();           // null: another amount every month, like electricity
            $t->unsignedTinyInteger('due_day')->default(1);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('expenses', function (Blueprint $t) {        // append-only; one that was wrong is undone by another with a minus
            $t->id();
            $t->uuid('uuid');
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('branch_id')->constrained();
            $t->foreignId('expense_kind_id')->nullable()->constrained();
            $t->foreignId('expense_plan_id')->nullable()->constrained();
            $t->char('month', 7);                                   // which month it is for
            $t->boolean('is_vat')->default(false);                  // VAT handed over to the government is no expense
            $t->string('method', 10);
            $t->bigInteger('amount');
            $t->date('day');
            $t->string('to_name', 120)->nullable();
            $t->string('trx', 60)->nullable();
            $t->string('note', 200)->nullable();
            $t->unsignedBigInteger('undoes')->nullable()->unique();
            $t->foreignId('created_by')->nullable()->constrained('members');
            $t->timestamp('created_at')->nullable();
            $t->unique(['salon_id', 'uuid']);
            $t->index(['salon_id', 'day']);
            $t->index(['expense_plan_id', 'month']);
        });
        Schema::create('transfers', function (Blueprint $t) {       // append-only: from the drawer to the bank, from bKash to cash
            $t->id();
            $t->uuid('uuid');
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('branch_id')->constrained();
            $t->string('from', 10);
            $t->string('to', 10);
            $t->unsignedBigInteger('amount');                       // what arrives
            $t->unsignedBigInteger('fee')->default(0);
            $t->date('day');
            $t->string('note', 200)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('members');
            $t->timestamp('created_at')->nullable();
            $t->unique(['salon_id', 'uuid']);
        });
        Schema::create('partners', function (Blueprint $t) {
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->string('name', 120);
            $t->string('phone', 20)->nullable();
            $t->unsignedSmallInteger('share')->default(0);          // of 10,000
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('profit_shares', function (Blueprint $t) {
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->char('month', 7);
            $t->bigInteger('profit');
            $t->boolean('live')->nullable()->default(true);         // null when taken back, so a month is shared once and can be shared again
            $t->foreignId('created_by')->nullable()->constrained('members');
            $t->timestamps();
            $t->unique(['salon_id', 'month', 'live']);
        });
        Schema::create('partner_moves', function (Blueprint $t) {   // append-only: plus is what the salon owes the partner
            $t->id();
            $t->uuid('uuid');
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('branch_id')->constrained();
            $t->foreignId('partner_id')->constrained();
            $t->foreignId('profit_share_id')->nullable()->constrained();
            $t->string('kind', 8);                                  // in, out, share
            $t->string('method', 10)->nullable();
            $t->bigInteger('amount');
            $t->date('day');
            $t->string('note', 200)->nullable();
            $t->unsignedBigInteger('undoes')->nullable()->unique();
            $t->foreignId('created_by')->nullable()->constrained('members');
            $t->timestamp('created_at')->nullable();
            $t->unique(['salon_id', 'uuid']);
        });
        Schema::create('closings', function (Blueprint $t) {        // append-only: the cash was counted
            $t->id();
            $t->uuid('uuid');
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('branch_id')->constrained();
            $t->date('day');
            $t->bigInteger('expected');                             // what the ledger said at that moment
            $t->unsignedBigInteger('counted');
            $t->bigInteger('diff');
            $t->boolean('is_first')->default(false);                // the first count is the money the drawer started with
            $t->json('notes')->nullable();                          // {"1000": 3, "500": 1}
            $t->unsignedBigInteger('taken')->default(0);
            $t->string('taken_to', 8)->nullable();                  // bank or owner
            $t->foreignId('partner_id')->nullable()->constrained();
            $t->string('note', 200)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('members');
            $t->timestamp('created_at')->nullable();
            $t->unique(['salon_id', 'uuid']);
            $t->index(['branch_id', 'day']);
        });
        Schema::create('cheques', function (Blueprint $t) {         // money only when the bank has cleared it
            $t->id();
            $t->uuid('uuid');
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('branch_id')->constrained();
            $t->string('way', 4);                                   // in or out
            $t->foreignId('customer_id')->nullable()->constrained();
            $t->foreignId('supplier_id')->nullable()->constrained();
            $t->foreignId('expense_kind_id')->nullable()->constrained();
            $t->string('to_name', 120)->nullable();
            $t->string('bank', 80)->nullable();
            $t->string('number', 40);
            $t->unsignedBigInteger('amount');
            $t->date('due_on');
            $t->string('status', 10)->default('waiting');           // waiting, cleared, bounced, cancelled
            $t->date('done_on')->nullable();
            $t->string('note', 200)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('members');
            $t->timestamps();
            $t->unique(['salon_id', 'uuid']);
            $t->index(['salon_id', 'status', 'due_on']);
        });

        foreach (DB::table('salons')->pluck('id') as $salon) {
            foreach (Defaults::EXPENSES as $n => [$bn, $en]) {
                DB::table('expense_kinds')->insert(['salon_id' => $salon, 'name' => $bn, 'name_en' => $en, 'sort' => $n, 'created_at' => now(), 'updated_at' => now()]);
            }
        }

        $stop = DB::getDriverName() === 'sqlite' ? "SELECT RAISE(ABORT, 'append-only');" : "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'append-only';";
        foreach (self::LOCKED as $table) {
            foreach (['update', 'delete'] as $what) {
                try {
                    DB::unprepared("CREATE TRIGGER {$table}_no_{$what} BEFORE ".strtoupper($what)." ON {$table} FOR EACH ROW BEGIN {$stop} END");
                } catch (QueryException $e) {
                    Log::warning("The trigger {$table}_no_{$what} was not made: ".$e->getMessage());
                }
            }
        }
    }

    public function down(): void
    {
        foreach (['cheques', 'closings', 'partner_moves', 'profit_shares', 'partners', 'transfers', 'expenses', 'expense_plans', 'expense_kinds'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
