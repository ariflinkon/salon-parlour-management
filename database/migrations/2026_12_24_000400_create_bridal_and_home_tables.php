<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/** Phase 2: bridal files with their events, and work at the customer's home. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('areas', function (Blueprint $t) {
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->string('name', 80);
            $t->unsignedBigInteger('charge')->default(0);
            $t->unsignedSmallInteger('travel_min')->default(30);    // one way
            $t->boolean('is_active')->default(true);
            $t->unsignedInteger('sort')->default(0);
            $t->timestamps();
        });
        Schema::create('home_visits', function (Blueprint $t) {
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('booking_id')->unique()->constrained()->cascadeOnDelete();
            $t->foreignId('area_id')->nullable()->constrained();
            $t->text('address');                                    // encrypted
            $t->text('contact')->nullable();                        // encrypted: whom to call when something happens
            $t->unsignedSmallInteger('travel_min')->default(0);
            $t->unsignedBigInteger('charge')->default(0);
            $t->json('kit');                                        // [{"text": "", "done": false}]
            $t->timestamps();
        });
        Schema::create('visit_checks', function (Blueprint $t) {    // who arrived and who is back
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('home_visit_id')->constrained()->cascadeOnDelete();
            $t->foreignId('member_id')->constrained();
            $t->string('kind', 8);                                  // arrived or back
            $t->dateTime('at');
            $t->foreignId('noted_by')->constrained('members');
            $t->unique(['home_visit_id', 'member_id', 'kind']);
        });

        Schema::create('bridal_packages', function (Blueprint $t) {
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->string('name', 120);
            $t->json('items');                                      // [{"event": "wedding", "service_id": 1, "for_whom": null, "price": 1500000}]
            $t->string('note', 500)->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('bridal_files', function (Blueprint $t) {
            $t->id();
            $t->uuid('uuid');
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('branch_id')->constrained();
            $t->unsignedBigInteger('number');
            $t->string('code', 32)->unique();                       // the address of the quotation
            $t->foreignId('customer_id')->constrained();
            $t->string('status', 10)->default('quote');             // quote, booked, done, cancelled
            $t->foreignId('bridal_package_id')->nullable()->constrained();
            $t->unsignedBigInteger('discount')->default(0);         // of the services, never of the travel
            $t->json('terms');                                      // {"cancel": "", "change": "", "refund": ""}
            $t->string('note', 1000)->nullable();
            $t->date('valid_until')->nullable();
            $t->dateTime('booked_at')->nullable();
            $t->dateTime('cancelled_at')->nullable();
            $t->string('cancel_reason', 200)->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->foreignId('created_by')->constrained('members');
            $t->timestamps();
            $t->unique(['salon_id', 'uuid']);
            $t->unique(['salon_id', 'number']);
            $t->index(['salon_id', 'status']);
        });
        Schema::create('bridal_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('bridal_file_id')->constrained()->cascadeOnDelete();
            $t->string('kind', 10);                                 // trial, mehedi, holud, akd, wedding, reception, other
            $t->dateTime('starts_at');
            $t->dateTime('ready_at')->nullable();                   // when the bride has to be ready
            $t->boolean('at_home')->default(false);
            $t->foreignId('area_id')->nullable()->constrained();
            $t->text('address')->nullable();                        // encrypted
            $t->unsignedBigInteger('charge')->default(0);
            $t->string('note', 500)->nullable();
            $t->foreignId('booking_id')->nullable()->constrained(); // once the file is booked
            $t->timestamps();
            $t->index(['salon_id', 'starts_at']);
        });
        Schema::create('bridal_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('bridal_event_id')->constrained()->cascadeOnDelete();
            $t->foreignId('service_id')->constrained();
            $t->string('name', 120);
            $t->string('for_whom', 80)->nullable();                 // the bride, or who comes with her
            $t->unsignedBigInteger('price');
            $t->foreignId('member_id')->nullable()->constrained();
            $t->unsignedSmallInteger('minutes');
            $t->dateTime('starts_at')->nullable();                  // empty: after the one before
            $t->foreignId('booking_item_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamps();
        });
        Schema::create('bridal_dues', function (Blueprint $t) {     // the instalments that were agreed
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('bridal_file_id')->constrained()->cascadeOnDelete();
            $t->date('day');
            $t->unsignedBigInteger('amount');
            $t->index(['salon_id', 'day']);
        });
        Schema::create('bridal_checks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('bridal_file_id')->constrained()->cascadeOnDelete();
            $t->string('text', 160);
            $t->foreignId('member_id')->nullable()->constrained();  // whose job it is
            $t->dateTime('done_at')->nullable();
            $t->foreignId('done_by')->nullable()->constrained('members');
        });
        Schema::create('bridal_accepts', function (Blueprint $t) {  // append-only: what exactly was agreed, by whom and when
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('bridal_file_id')->constrained();
            $t->string('name', 120);
            $t->string('how', 8);                                   // online or counter
            $t->foreignId('member_id')->nullable()->constrained();  // who wrote it down at the counter
            $t->char('hash', 64);
            $t->json('agreed');
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('photos', function (Blueprint $t) {
            $t->id();
            $t->uuid('uuid')->unique();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('customer_id')->constrained();
            $t->foreignId('bridal_file_id')->nullable()->constrained();
            $t->string('kind', 8);                                  // idea, before, after
            $t->string('consent', 8)->nullable();                   // record or promo; not needed for an idea
            $t->dateTime('consent_at')->nullable();
            $t->string('note', 200)->nullable();
            $t->unsignedInteger('bytes');
            $t->foreignId('created_by')->constrained('members');
            $t->timestamps();
        });
        // Without a foreign key: SQLite would build these tables again for one, and lose the triggers that lock them.
        foreach (['bills', 'payments', 'advance_moves'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->unsignedBigInteger('bridal_file_id')->nullable()->index());
        }
        $stop = DB::getDriverName() === 'sqlite' ? "SELECT RAISE(ABORT, 'append-only');" : "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'append-only';";
        foreach (['update', 'delete'] as $what) {
            try {
                DB::unprepared("CREATE TRIGGER bridal_accepts_no_{$what} BEFORE ".strtoupper($what)." ON bridal_accepts FOR EACH ROW BEGIN {$stop} END");
            } catch (QueryException $e) {
                Log::warning("The trigger bridal_accepts_no_{$what} was not made: ".$e->getMessage());
            }
        }
    }

    public function down(): void
    {
        foreach (['bills', 'payments', 'advance_moves'] as $table) {
            Schema::table($table, function (Blueprint $t): void {
                $t->dropIndex(['bridal_file_id']);
                $t->dropColumn('bridal_file_id');
            });
        }
        foreach (['photos', 'bridal_accepts', 'bridal_checks', 'bridal_dues', 'bridal_items', 'bridal_events', 'bridal_files', 'bridal_packages', 'visit_checks', 'home_visits', 'areas'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
