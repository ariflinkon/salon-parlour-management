<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/** Phase 3: commission, attendance, wages, and how good the work was. */
return new class extends Migration
{
    /** These only grow, in the model and in the database. */
    private const LOCKED = ['commission_rates', 'target_plans', 'commission_lines', 'pay_terms', 'pay_entries', 'staff_payments'];

    public function up(): void
    {
        // ------------------------------------------------------------ commission
        Schema::create('commission_rates', function (Blueprint $t) {
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('member_id')->nullable()->constrained();  // null: everybody
            $t->string('kind', 8);                                  // service or product
            $t->foreignId('service_category_id')->nullable()->constrained();
            $t->foreignId('service_id')->nullable()->constrained();
            $t->foreignId('product_id')->nullable()->constrained();
            $t->unsignedSmallInteger('percent')->nullable();        // of 10,000
            $t->unsignedBigInteger('flat')->nullable();             // poisha for one piece; both null: from this day the more general rate counts again
            $t->date('starts_on');
            $t->foreignId('created_by')->nullable()->constrained('members');
            $t->timestamp('created_at')->nullable();
            $t->index(['salon_id', 'starts_on']);
        });
        Schema::create('target_plans', function (Blueprint $t) {
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('member_id')->nullable()->constrained();
            $t->date('starts_on');                                  // the first day of a month
            $t->json('slabs');                                      // [{"from": 5000000, "percent": 200}], empty for no target
            $t->boolean('whole')->default(false);                   // the percent counts for all sales of the month, not only for what is above the step
            $t->foreignId('created_by')->nullable()->constrained('members');
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('commission_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('branch_id')->constrained();
            $t->foreignId('member_id')->constrained();
            $t->foreignId('bill_id')->constrained();
            $t->foreignId('bill_item_id')->constrained();
            $t->string('kind', 8);                                  // bill, refund, void, rate (a rate that counts from an earlier day), redo
            $t->date('day');
            $t->bigInteger('sale');                                 // their part of what the customer pays, for targets
            $t->bigInteger('base');                                 // what the percent was taken of
            $t->string('basis', 5);                                 // net (after the discount) or gross
            $t->unsignedSmallInteger('percent')->nullable();
            $t->unsignedBigInteger('flat')->nullable();
            $t->bigInteger('amount');
            $t->timestamp('created_at')->nullable();
            $t->index(['member_id', 'day']);
            $t->index('bill_item_id');
        });

        // ------------------------------------------------------------ attendance
        Schema::create('shifts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->string('name', 60);
            $t->unsignedSmallInteger('from');                       // minutes of the day
            $t->unsignedSmallInteger('to');
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('rosters', function (Blueprint $t) {         // one day that differs from the usual week
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('member_id')->constrained()->cascadeOnDelete();
            $t->date('day');
            $t->foreignId('shift_id')->nullable()->constrained();   // null: a day off
            $t->unsignedSmallInteger('from')->nullable();
            $t->unsignedSmallInteger('to')->nullable();
            $t->unique(['member_id', 'day']);
        });
        Schema::create('leaves', function (Blueprint $t) {
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('member_id')->constrained()->cascadeOnDelete();
            $t->date('from_day');
            $t->date('to_day');
            $t->string('kind', 10);                                 // casual, sick, festival, other
            $t->boolean('is_paid')->default(true);
            $t->string('status', 10)->default('asked');             // asked, approved, refused, dropped
            $t->string('reason', 200)->nullable();
            $t->foreignId('decided_by')->nullable()->constrained('members');
            $t->timestamp('decided_at')->nullable();
            $t->timestamps();
            $t->index(['salon_id', 'status', 'from_day']);
        });
        Schema::create('attendances', function (Blueprint $t) {
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('member_id')->constrained()->cascadeOnDelete();
            $t->date('day');
            $t->string('status', 8);                                // present, half, absent
            $t->dateTime('in_at')->nullable();
            $t->dateTime('out_at')->nullable();
            $t->unsignedSmallInteger('overtime_min')->nullable();   // null: nobody has decided yet
            $t->string('note', 160)->nullable();
            $t->foreignId('noted_by')->nullable()->constrained('members');
            $t->timestamps();
            $t->unique(['member_id', 'day']);
            $t->index(['salon_id', 'day']);
        });

        // ------------------------------------------------------------ wages
        Schema::create('pay_terms', function (Blueprint $t) {
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('member_id')->constrained();
            $t->date('starts_on');
            $t->unsignedBigInteger('salary');                       // a month
            $t->unsignedBigInteger('overtime')->default(0);         // an hour
            $t->bigInteger('board')->default(0);                    // food and lodging a month: plus is paid to them, minus is taken off
            $t->boolean('cut_absent')->default(true);
            $t->foreignId('created_by')->nullable()->constrained('members');
            $t->timestamp('created_at')->nullable();
            $t->index(['member_id', 'starts_on']);
        });
        Schema::create('pay_entries', function (Blueprint $t) {
            $t->id();
            $t->uuid('uuid');
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('member_id')->constrained();
            $t->string('kind', 8);                                  // bonus, extra, cut
            $t->char('month', 7);
            $t->bigInteger('amount');                               // plus; minus only in the row that takes another one back
            $t->string('reason', 160)->nullable();
            $t->foreignId('undoes')->nullable()->unique()->constrained('pay_entries');
            $t->foreignId('created_by')->nullable()->constrained('members');
            $t->timestamp('created_at')->nullable();
            $t->unique(['salon_id', 'uuid']);
            $t->index(['member_id', 'month']);
        });
        Schema::create('pay_slips', function (Blueprint $t) {
            $t->id();
            $t->uuid('uuid');
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('branch_id')->constrained();
            $t->foreignId('member_id')->constrained();
            $t->unsignedBigInteger('number');
            $t->char('month', 7);
            $t->boolean('live')->nullable()->default(true);         // null when void, so a month can get a new slip but never two
            foreach (['salary', 'absent', 'overtime', 'commission', 'target', 'tips', 'board', 'bonus', 'extra', 'cut', 'advance', 'carried', 'net'] as $part) {
                $t->bigInteger($part)->default(0);
            }
            $t->json('facts');                                      // days, hours and rates behind the amounts
            $t->foreignId('created_by')->nullable()->constrained('members');
            $t->foreignId('voided_by')->nullable()->constrained('members');
            $t->timestamp('voided_at')->nullable();
            $t->string('void_reason', 190)->nullable();
            $t->timestamps();
            $t->unique(['salon_id', 'uuid']);
            $t->unique(['member_id', 'month', 'live']);
        });
        Schema::create('staff_payments', function (Blueprint $t) {
            $t->id();
            $t->uuid('uuid');
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('branch_id')->constrained();
            $t->foreignId('member_id')->constrained();
            $t->foreignId('pay_slip_id')->nullable()->constrained();
            $t->string('kind', 8);                                  // advance, tips, salary
            $t->string('method', 10);
            $t->bigInteger('amount');                               // plus: to them; minus: given back, or a payment taken back
            $t->string('trx', 60)->nullable();
            $t->date('day');
            $t->string('note', 190)->nullable();
            $t->foreignId('undoes')->nullable()->unique()->constrained('staff_payments');
            $t->foreignId('created_by')->nullable()->constrained('members');
            $t->timestamp('created_at')->nullable();
            $t->unique(['salon_id', 'uuid']);
            $t->index(['member_id', 'kind']);
            $t->index(['branch_id', 'day']);
        });

        // ------------------------------------------------------------ quality
        Schema::create('ratings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('bill_id')->unique()->constrained();
            $t->char('code', 20)->unique();
            $t->string('source', 8)->nullable();                    // online, or counter when reception wrote down what was said
            $t->string('comment', 600)->nullable();
            $t->dateTime('rated_at')->nullable();
            $t->timestamps();
        });
        Schema::create('rating_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('rating_id')->constrained()->cascadeOnDelete();
            $t->foreignId('bill_item_id')->constrained();
            $t->unsignedTinyInteger('stars');
            $t->unique(['rating_id', 'bill_item_id']);
        });
        Schema::create('redos', function (Blueprint $t) {           // work that had to be done again, free of charge
            $t->id();
            $t->uuid('uuid');
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('bill_item_id')->constrained();
            $t->foreignId('member_id')->constrained();              // who does it again
            $t->date('day');
            $t->string('reason', 200);
            $t->boolean('moved')->default(false);                   // the commission went along
            $t->foreignId('created_by')->nullable()->constrained('members');
            $t->timestamps();
            $t->unique(['salon_id', 'uuid']);
        });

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
        foreach (['redos', 'rating_items', 'ratings', 'staff_payments', 'pay_slips', 'pay_entries', 'pay_terms', 'attendances', 'leaves', 'rosters', 'shifts', 'commission_lines', 'target_plans', 'commission_rates'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
