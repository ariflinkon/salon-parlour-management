<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/** Phase 5: what the salon knows of a customer, and everything that is paid before the service: packages, memberships and gift cards. */
return new class extends Migration
{
    private const LOCKED = ['pass_moves', 'gift_moves', 'point_moves'];

    public function up(): void
    {
        Schema::table('customers', function (Blueprint $t) {
            $t->char('birthday', 5)->nullable();                    // month and day; nobody needs the year
            $t->unsignedBigInteger('referred_by')->nullable()->index();
            $t->boolean('wants_offers')->default(true);             // false: is on no list for offers and invitations
            $t->text('care')->nullable();                           // encrypted: allergies and skin
        });
        Schema::table('services', function (Blueprint $t) {
            $t->unsignedSmallInteger('again_days')->nullable();     // after so many days it is time again
            $t->boolean('patch_test')->default(false);              // needs a test on the skin first
        });
        Schema::table('bills', function (Blueprint $t) {
            $t->unsignedBigInteger('vat')->default(0);              // all of it, on top of the prices or inside them
        });
        Schema::table('bill_items', function (Blueprint $t) {
            $t->unsignedBigInteger('pass_item_id')->nullable()->index();
            $t->unsignedBigInteger('place_id')->nullable();
            $t->unsignedBigInteger('vat')->default(0);
            $t->unsignedBigInteger('added')->default(0);            // the part of the VAT that came on top of the price
        });
        Schema::table('photos', function (Blueprint $t) {
            $t->date('day')->nullable();
            $t->unsignedBigInteger('service_id')->nullable();
            $t->boolean('is_shown')->default(false);                // in the gallery of the booking page; only with consent for it
        });

        Schema::create('plans', function (Blueprint $t) {           // what can be bought: so many services, or a membership
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->string('kind', 8);                                  // pass or member
            $t->string('name', 120);
            $t->unsignedBigInteger('price');
            $t->unsignedSmallInteger('days')->nullable();           // how long it is good; null for ever, never for a membership
            $t->json('items')->nullable();                          // [{"service_id": 1, "qty": 5}]
            $t->unsignedSmallInteger('discount')->default(0);       // of 10,000, for a member
            $t->boolean('products_too')->default(false);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('passes', function (Blueprint $t) {          // what somebody bought, with the terms of that day
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('branch_id')->constrained();
            $t->foreignId('customer_id')->constrained();
            $t->foreignId('plan_id')->constrained();
            $t->foreignId('bill_id')->constrained();
            $t->string('kind', 8);
            $t->string('name', 120);
            $t->unsignedBigInteger('price');
            $t->unsignedSmallInteger('discount')->default(0);
            $t->boolean('products_too')->default(false);
            $t->date('starts_on');
            $t->date('ends_on')->nullable();                        // the last good day
            $t->string('status', 8)->default('live');               // live, ended, void, returned
            $t->timestamps();
            $t->index(['salon_id', 'customer_id', 'status']);
        });
        Schema::create('pass_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('pass_id')->constrained('passes');
            $t->foreignId('service_id')->constrained();
            $t->unsignedSmallInteger('qty');
            $t->unsignedBigInteger('value');                        // its part of the price
        });
        Schema::create('pass_moves', function (Blueprint $t) {      // append-only: what is left of it is the sum
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('pass_id')->constrained('passes');
            $t->foreignId('pass_item_id')->nullable()->constrained();
            $t->foreignId('bill_id')->nullable()->constrained();
            $t->string('kind', 8);                                  // sold, use, void, earn, end, return
            $t->smallInteger('qty')->default(0);
            $t->bigInteger('amount');
            $t->date('day');
            $t->foreignId('created_by')->nullable()->constrained('members');
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('gift_cards', function (Blueprint $t) {
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('branch_id')->constrained();
            $t->foreignId('bill_id')->constrained();
            $t->string('code', 12);
            $t->unsignedBigInteger('value');
            $t->string('to_name', 120)->nullable();
            $t->string('message', 200)->nullable();
            $t->date('ends_on')->nullable();
            $t->string('status', 8)->default('live');
            $t->timestamps();
            $t->unique(['salon_id', 'code']);
        });
        Schema::create('gift_moves', function (Blueprint $t) {      // append-only
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('gift_card_id')->constrained();
            $t->foreignId('bill_id')->nullable()->constrained();
            $t->string('kind', 8);                                  // sold, use, void, end, return
            $t->bigInteger('amount');
            $t->date('day');
            $t->foreignId('created_by')->nullable()->constrained('members');
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('point_moves', function (Blueprint $t) {     // append-only; a point is worth one taka on a later bill
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('customer_id')->constrained();
            $t->foreignId('bill_id')->nullable()->constrained();
            $t->string('kind', 8);                                  // earn, use, refer, bonus, refund, void, fix
            $t->integer('points');
            $t->string('note', 200)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('members');
            $t->timestamp('created_at')->nullable();
            $t->index(['customer_id', 'kind']);
        });
        Schema::create('offers', function (Blueprint $t) {
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->string('name', 120);
            $t->unsignedSmallInteger('percent')->nullable();        // of 10,000
            $t->unsignedBigInteger('amount')->nullable();
            $t->unsignedBigInteger('min_total')->default(0);
            $t->json('service_ids')->nullable();                    // null: every service
            $t->string('who', 8)->default('all');                   // all, birthday or new
            $t->date('from_day')->nullable();
            $t->date('to_day')->nullable();
            $t->json('weekdays')->nullable();                       // the quiet days
            $t->unsignedSmallInteger('from_min')->nullable();       // the quiet hours, by the clock of the bill
            $t->unsignedSmallInteger('to_min')->nullable();
            $t->boolean('is_online')->default(false);               // is told on the booking page
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('bill_offers', function (Blueprint $t) {     // discounts by a rule, not by a person
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('bill_id')->constrained();
            $t->string('kind', 8);                                  // member, offer or points
            $t->foreignId('offer_id')->nullable()->constrained();
            $t->string('name', 120);
            $t->unsignedBigInteger('amount');
        });

        Schema::create('formulas', function (Blueprint $t) {        // what was mixed for her hair the last time
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('customer_id')->constrained();
            $t->foreignId('service_id')->nullable()->constrained();
            $t->date('day');
            $t->text('text');                                       // encrypted
            $t->foreignId('created_by')->constrained('members');
            $t->timestamps();
        });
        Schema::create('patch_tests', function (Blueprint $t) {
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('customer_id')->constrained();
            $t->string('what', 120);
            $t->date('day');
            $t->string('result', 8)->default('waiting');            // waiting, ok or reaction
            $t->text('note')->nullable();                           // encrypted
            $t->foreignId('created_by')->constrained('members');
            $t->timestamps();
        });
        Schema::create('nudges', function (Blueprint $t) {          // who was invited again, so that nobody is asked twice
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('customer_id')->constrained();
            $t->string('kind', 8);                                  // away, again or birthday
            $t->foreignId('service_id')->nullable()->constrained();
            $t->date('day');
            $t->foreignId('created_by')->nullable()->constrained('members');
            $t->timestamps();
            $t->index(['salon_id', 'kind', 'day']);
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
        foreach (['nudges', 'patch_tests', 'formulas', 'bill_offers', 'offers', 'point_moves', 'gift_moves', 'gift_cards', 'pass_moves', 'pass_items', 'passes', 'plans'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('customers', fn (Blueprint $t) => $t->dropColumn(['birthday', 'referred_by', 'wants_offers', 'care']));
        Schema::table('services', fn (Blueprint $t) => $t->dropColumn(['again_days', 'patch_test']));
        Schema::table('bills', fn (Blueprint $t) => $t->dropColumn('vat'));
        Schema::table('bill_items', fn (Blueprint $t) => $t->dropColumn(['pass_item_id', 'place_id', 'vat', 'added']));
        Schema::table('photos', fn (Blueprint $t) => $t->dropColumn(['day', 'service_id', 'is_shown']));
    }
};
