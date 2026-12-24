<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/** Phase 4: what is bought, used and sold, by batch and expiry; jewellery and dresses for rent; the papers for an inspection. */
return new class extends Migration
{
    private const LOCKED = ['supplier_payments', 'rental_moves'];

    public function up(): void
    {
        Schema::table('products', function (Blueprint $t) {
            $t->string('purpose', 5)->default('sale');              // sale, work (used in services) or both
            $t->string('unit', 5)->default('piece');                // piece, g or ml: what the stock is counted in
            $t->unsignedInteger('pack')->default(1);                // units in one bottle, tube or box; what is sold is always a whole one
            $t->unsignedSmallInteger('open_days')->nullable();      // how long it is good after opening
            $t->unsignedBigInteger('min_qty')->nullable();          // thousandths of a unit
            $t->string('brand', 80)->nullable();
            $t->string('importer', 160)->nullable();                // or the maker
            $t->string('country', 60)->nullable();
            $t->string('approval', 80)->nullable();                 // the number of BSTI or DGDA
        });
        Schema::create('suppliers', function (Blueprint $t) {
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->string('name', 120);
            $t->string('phone', 20)->nullable();
            $t->string('address', 200)->nullable();
            $t->string('note', 300)->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('purchases', function (Blueprint $t) {
            $t->id();
            $t->uuid('uuid');
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('branch_id')->constrained();
            $t->foreignId('supplier_id')->constrained();
            $t->unsignedInteger('number');
            $t->date('day');
            $t->string('invoice', 60)->nullable();                  // the number on the paper of the supplier
            $t->bigInteger('extra')->default(0);                    // transport, or with a minus a discount; shared over the lines
            $t->unsignedBigInteger('total');
            $t->string('note', 300)->nullable();
            $t->string('status', 8)->default('live');               // live or void
            $t->string('void_reason', 190)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('members');
            $t->timestamps();
            $t->unique(['salon_id', 'uuid']);
            $t->index(['supplier_id', 'day']);
        });
        Schema::create('stock_batches', function (Blueprint $t) {
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('branch_id')->constrained();
            $t->foreignId('product_id')->constrained();
            $t->foreignId('purchase_id')->nullable()->constrained();
            $t->string('code', 60)->nullable();                     // the batch number on the pack
            $t->date('expires_on')->nullable();                     // the last good day
            $t->timestamps();
            $t->index(['product_id', 'branch_id', 'expires_on']);
        });
        Schema::create('containers', function (Blueprint $t) {      // a pack that was opened
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('branch_id')->constrained();
            $t->foreignId('product_id')->constrained();
            $t->foreignId('batch_id')->constrained('stock_batches');
            $t->unsignedInteger('number');
            $t->unsignedBigInteger('size');                         // thousandths of a unit
            $t->date('opened_on');
            $t->date('use_by')->nullable();                         // the last good day: of the batch or after opening, whichever is first
            $t->date('finished_on')->nullable();
            $t->foreignId('opened_by')->nullable()->constrained('members');
            $t->timestamps();
            $t->index(['product_id', 'branch_id', 'finished_on']);
        });
        Schema::table('stock_moves', function (Blueprint $t) {
            $t->foreignId('batch_id')->nullable()->constrained('stock_batches');    // null: went out before anybody entered that it came in
            $t->foreignId('container_id')->nullable()->constrained();
            $t->bigInteger('cost')->default(0);                     // poisha, with the sign of the quantity
            $t->index(['ref_type', 'ref_id']);
        });
        Schema::create('supplier_payments', function (Blueprint $t) {
            $t->id();
            $t->uuid('uuid');
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('branch_id')->constrained();
            $t->foreignId('supplier_id')->constrained();
            $t->foreignId('purchase_id')->nullable()->constrained();
            $t->foreignId('undoes')->nullable()->constrained('supplier_payments');
            $t->string('method', 10);
            $t->bigInteger('amount');                               // plus: paid to them
            $t->string('trx', 60)->nullable();
            $t->string('note', 190)->nullable();
            $t->date('day');
            $t->foreignId('created_by')->nullable()->constrained('members');
            $t->timestamp('created_at')->nullable();
            $t->unique(['salon_id', 'uuid']);
        });

        // ------------------------------------------------------------ what a service takes
        Schema::create('recipe_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('service_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_id')->constrained();
            $t->string('length', 8)->default('');                   // empty: every length that has no amount of its own
            $t->unsignedBigInteger('qty');                          // thousandths of a unit
            $t->unique(['service_id', 'product_id', 'length']);
        });
        Schema::create('product_uses', function (Blueprint $t) {
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('branch_id')->constrained();
            $t->foreignId('service_id')->constrained();
            $t->foreignId('product_id')->constrained();
            $t->foreignId('member_id')->nullable()->constrained();
            $t->foreignId('booking_item_id')->nullable()->constrained();
            $t->foreignId('bill_item_id')->nullable()->constrained();
            $t->boolean('by_recipe')->default(false);               // nobody weighed it; taken as planned when the bill was made
            $t->unsignedBigInteger('planned');
            $t->unsignedBigInteger('used');
            $t->unsignedBigInteger('cost')->default(0);
            $t->string('reason', 190)->nullable();
            $t->date('day');
            $t->timestamps();
            $t->index(['salon_id', 'day']);
        });

        // ------------------------------------------------------------ for rent
        Schema::create('rental_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('branch_id')->constrained();
            $t->string('kind', 10);                                 // jewellery, dress, other
            $t->string('name', 120);
            $t->string('code', 40)->nullable();
            $t->string('size', 40)->nullable();
            $t->unsignedBigInteger('price');                        // for one rental, not for a day
            $t->unsignedBigInteger('deposit')->default(0);
            $t->unsignedBigInteger('value')->default(0);            // what it costs to replace
            $t->string('note', 300)->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('rentals', function (Blueprint $t) {
            $t->id();
            $t->uuid('uuid');
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('branch_id')->constrained();
            $t->foreignId('customer_id')->constrained();
            $t->foreignId('bridal_file_id')->nullable()->constrained();
            $t->foreignId('bill_id')->nullable()->constrained();
            $t->unsignedInteger('number');
            $t->date('from_day');
            $t->date('to_day');
            $t->string('status', 10)->default('booked');            // booked, out, back, cancelled
            $t->unsignedBigInteger('charge');
            $t->unsignedBigInteger('deposit');                      // what was agreed; what came is in rental_moves
            $t->string('note', 300)->nullable();
            $t->timestamp('out_at')->nullable();
            $t->timestamp('back_at')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('members');
            $t->timestamps();
            $t->unique(['salon_id', 'uuid']);
            $t->index(['salon_id', 'status', 'to_day']);
        });
        Schema::create('rental_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('rental_id')->constrained()->cascadeOnDelete();
            $t->foreignId('rental_item_id')->constrained();
            $t->unsignedBigInteger('price');
            $t->string('state', 8)->nullable();                     // when it came back: ok, damaged, lost
            $t->string('note', 190)->nullable();
        });
        Schema::create('rental_days', function (Blueprint $t) {     // the lock: one thing is with one customer on one day
            $t->foreignId('rental_item_id')->constrained()->cascadeOnDelete();
            $t->date('day');
            $t->foreignId('rental_id')->constrained()->cascadeOnDelete();
            $t->primary(['rental_item_id', 'day']);
        });
        Schema::create('rental_moves', function (Blueprint $t) {
            $t->id();
            $t->uuid('uuid');
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('rental_id')->constrained();
            $t->string('kind', 8);                                  // deposit, return, keep (for what was damaged or late)
            $t->string('method', 10)->nullable();
            $t->bigInteger('amount');                               // plus: the salon holds more
            $t->string('trx', 60)->nullable();
            $t->date('day');
            $t->foreignId('created_by')->nullable()->constrained('members');
            $t->timestamp('created_at')->nullable();
            $t->unique(['salon_id', 'uuid']);
        });

        // ------------------------------------------------------------ papers
        Schema::create('papers', function (Blueprint $t) {          // a licence, or the picture of a purchase receipt
            $t->id();
            $t->uuid('uuid')->unique();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('purchase_id')->nullable()->constrained();
            $t->string('kind', 8);                                  // trade, vat, fire, other, receipt
            $t->string('name', 120)->nullable();
            $t->string('number', 80)->nullable();
            $t->date('expires_on')->nullable();
            $t->unsignedInteger('bytes')->default(0);               // of the picture; 0 for none
            $t->foreignId('created_by')->nullable()->constrained('members');
            $t->timestamps();
            $t->index(['salon_id', 'kind']);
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
        foreach (['papers', 'rental_moves', 'rental_days', 'rental_lines', 'rentals', 'rental_items', 'product_uses', 'recipe_items', 'supplier_payments'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('stock_moves', function (Blueprint $t) {
            $t->dropConstrainedForeignId('container_id');
            $t->dropConstrainedForeignId('batch_id');
            $t->dropIndex(['ref_type', 'ref_id']);
            $t->dropColumn('cost');
        });
        foreach (['containers', 'stock_batches', 'purchases', 'suppliers'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('products', fn (Blueprint $t) => $t->dropColumn(['purpose', 'unit', 'pack', 'open_days', 'min_qty', 'brand', 'importer', 'country', 'approval']));
    }
};
