<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 1: tenants, people, services, bookings, tokens, bills and the append-only ledgers. Money is whole poisha everywhere. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_settings', function (Blueprint $t) {
            $t->string('name', 60)->primary();
            $t->longText('value');
            $t->timestamps();
        });

        // A salon is a tenant. Every table below carries salon_id and every model is scoped by it.
        Schema::create('salons', function (Blueprint $t) {
            $t->id();
            $t->uuid('uuid')->unique();
            $t->unsignedBigInteger('hub_user_id')->nullable()->unique();
            $t->string('slug', 60)->unique();
            $t->string('kind', 20);
            $t->string('name', 120);
            $t->string('phone', 20)->nullable();
            $t->string('address', 300)->nullable();
            $t->string('logo', 200)->nullable();
            $t->json('settings');
            $t->json('access')->nullable();
            $t->timestamp('access_checked_at')->nullable();
            $t->string('tv_key', 40)->unique();
            $t->boolean('is_demo')->default(false);
            $t->timestamps();
        });
        Schema::create('branches', function (Blueprint $t) {
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->string('name', 80);
            $t->json('hours');                                      // weekday 0 (Sunday) to 6: {"from": 600, "to": 1260} in minutes, or null when closed
            $t->json('closed_dates')->nullable();
            $t->timestamps();
        });
        Schema::create('members', function (Blueprint $t) {
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('branch_id')->constrained();
            $t->unsignedBigInteger('hub_user_id')->nullable()->index();
            $t->string('name', 80);
            $t->string('role', 12);
            $t->string('gender', 8)->nullable();
            $t->string('level', 10)->default('senior');
            $t->string('phone', 20)->nullable();
            $t->string('pin', 100)->nullable();
            $t->unsignedTinyInteger('pin_misses')->default(0);
            $t->timestamp('pin_locked_until')->nullable();
            $t->boolean('takes_bookings')->default(true);
            $t->boolean('is_active')->default(true);
            $t->json('hours')->nullable();                          // null: the hours of the branch
            $t->unsignedInteger('sort')->default(0);
            $t->timestamps();
        });
        Schema::create('devices', function (Blueprint $t) {
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('member_id')->nullable()->constrained()->cascadeOnDelete(); // a phone of one person, or null for the counter
            $t->string('name', 80);
            $t->string('token', 64)->nullable()->unique();
            $t->string('join_code', 64)->nullable()->unique();
            $t->timestamp('join_until')->nullable();
            $t->timestamp('seen_at')->nullable();
            $t->timestamps();
        });
        Schema::create('logins', function (Blueprint $t) {
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('member_id')->constrained()->cascadeOnDelete();
            $t->foreignId('device_id')->nullable()->constrained()->cascadeOnDelete();
            $t->string('token', 64)->unique();
            $t->string('agent', 200)->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamp('seen_at')->nullable();
            $t->timestamps();
        });

        Schema::create('service_categories', function (Blueprint $t) {
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->string('name', 80);
            $t->string('name_en', 80)->nullable();
            $t->unsignedInteger('sort')->default(0);
            $t->timestamps();
        });
        Schema::create('services', function (Blueprint $t) {
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('service_category_id')->constrained();
            $t->string('name', 120);
            $t->string('name_en', 120)->nullable();
            $t->unsignedSmallInteger('work_min');
            $t->unsignedSmallInteger('wait_min')->default(0);       // colour sets: the chair is busy, the person is not
            $t->unsignedSmallInteger('finish_min')->default(0);
            $t->string('place', 8)->default('chair');               // chair, room or none
            $t->unsignedBigInteger('price')->nullable();            // null: not decided yet
            $t->string('price_by', 8)->default('one');              // one, length, level or both
            $t->boolean('is_online')->default(true);
            $t->boolean('is_active')->default(true);
            $t->unsignedInteger('sort')->default(0);
            $t->timestamps();
        });
        Schema::create('service_prices', function (Blueprint $t) {
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('service_id')->constrained()->cascadeOnDelete();
            $t->string('length', 10)->default('');                  // short, medium, long, extra; empty: any
            $t->string('level', 10)->default('');                   // junior, senior, expert; empty: any
            $t->unsignedBigInteger('price');
            $t->unique(['service_id', 'length', 'level']);
        });
        Schema::create('member_service', function (Blueprint $t) { // nothing here for a person: does every service
            $t->foreignId('member_id')->constrained()->cascadeOnDelete();
            $t->foreignId('service_id')->constrained()->cascadeOnDelete();
            $t->primary(['member_id', 'service_id']);
        });
        Schema::create('places', function (Blueprint $t) {
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('branch_id')->constrained();
            $t->string('name', 60);
            $t->string('kind', 8);                                  // chair or room
            $t->boolean('is_active')->default(true);
            $t->unsignedInteger('sort')->default(0);
            $t->timestamps();
        });
        Schema::create('customers', function (Blueprint $t) {
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->string('name', 120);
            $t->string('phone', 20)->nullable();
            $t->string('gender', 8)->nullable();
            $t->string('note', 500)->nullable();
            $t->boolean('is_blocked')->default(false);              // may not ask for a time online
            $t->timestamps();
            $t->unique(['salon_id', 'phone']);
            $t->index(['salon_id', 'name']);
        });

        Schema::create('bookings', function (Blueprint $t) {
            $t->id();
            $t->uuid('uuid');
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('branch_id')->constrained();
            $t->foreignId('customer_id')->nullable()->constrained();
            $t->string('code', 16)->unique();                       // for the status page of an online request
            $t->string('source', 10);                               // counter, online, walkin
            $t->string('status', 10);                               // requested, confirmed, serving, done, cancelled, no_show
            $t->date('day');
            $t->dateTime('starts_at');
            $t->dateTime('ends_at');
            $t->string('want_gender', 8)->nullable();
            $t->string('note', 500)->nullable();
            $t->string('cancel_reason', 200)->nullable();
            $t->uuid('series')->nullable()->index();
            $t->dateTime('reminded_at')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->foreignId('created_by')->nullable()->constrained('members');
            $t->timestamps();
            $t->unique(['salon_id', 'uuid']);
            $t->index(['salon_id', 'branch_id', 'day']);
            $t->index(['salon_id', 'status']);
        });
        Schema::create('booking_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('booking_id')->constrained()->cascadeOnDelete();
            $t->foreignId('service_id')->constrained();
            $t->foreignId('member_id')->nullable()->constrained();
            $t->foreignId('place_id')->nullable()->constrained();
            $t->string('name', 120);
            $t->string('length', 10)->default('');
            $t->unsignedBigInteger('price')->nullable();
            $t->dateTime('starts_at');
            $t->unsignedSmallInteger('work_min');
            $t->unsignedSmallInteger('wait_min')->default(0);
            $t->unsignedSmallInteger('finish_min')->default(0);
            $t->timestamps();
        });
        Schema::create('time_blocks', function (Blueprint $t) {     // break, leave, or a chair out of order
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('member_id')->nullable()->constrained()->cascadeOnDelete();
            $t->foreignId('place_id')->nullable()->constrained()->cascadeOnDelete();
            $t->dateTime('starts_at');
            $t->dateTime('ends_at');
            $t->string('reason', 120)->nullable();
            $t->timestamps();
        });
        // One row for every five minutes somebody or something is taken. The primary key is what makes a double booking impossible,
        // whichever device, process or script writes it.
        Schema::create('busy_slots', function (Blueprint $t) {
            $t->char('kind', 1);                                    // m: member, p: place
            $t->unsignedBigInteger('target_id');
            $t->unsignedInteger('slot');                            // unix time / 300
            $t->unsignedBigInteger('salon_id')->index();
            $t->foreignId('booking_item_id')->nullable()->constrained()->cascadeOnDelete();
            $t->foreignId('time_block_id')->nullable()->constrained()->cascadeOnDelete();
            $t->primary(['kind', 'target_id', 'slot']);
        });
        Schema::create('waitlist', function (Blueprint $t) {
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('branch_id')->constrained();
            $t->foreignId('customer_id')->constrained();
            $t->json('services');
            $t->foreignId('member_id')->nullable()->constrained();
            $t->date('day');
            $t->unsignedSmallInteger('from_min')->nullable();
            $t->unsignedSmallInteger('to_min')->nullable();
            $t->string('note', 300)->nullable();
            $t->string('status', 10)->default('waiting');           // waiting, booked, dropped
            $t->timestamps();
            $t->index(['salon_id', 'status', 'day']);
        });
        Schema::create('tokens', function (Blueprint $t) {
            $t->id();
            $t->uuid('uuid');
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('branch_id')->constrained();
            $t->date('day');
            $t->unsignedInteger('number');
            $t->foreignId('customer_id')->nullable()->constrained();
            $t->string('name', 120)->nullable();
            $t->json('services');                                   // [{"id": 1, "length": ""}]
            $t->foreignId('member_id')->nullable()->constrained();
            $t->string('want_gender', 8)->nullable();
            $t->string('status', 10)->default('waiting');           // waiting, serving, done, left
            $t->foreignId('booking_id')->nullable()->constrained();
            $t->dateTime('called_at')->nullable();
            $t->timestamps();
            $t->unique(['branch_id', 'day', 'number']);
            $t->unique(['salon_id', 'uuid']);
        });
        Schema::create('counters', function (Blueprint $t) {
            $t->unsignedBigInteger('salon_id');
            $t->string('name', 60);
            $t->unsignedBigInteger('value')->default(0);
            $t->primary(['salon_id', 'name']);
        });

        Schema::create('products', function (Blueprint $t) {
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->string('name', 120);
            $t->string('barcode', 60)->nullable();
            $t->unsignedBigInteger('price');
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->index(['salon_id', 'barcode']);
        });
        Schema::create('stock_moves', function (Blueprint $t) {     // append-only
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('branch_id')->constrained();
            $t->foreignId('product_id')->constrained();
            $t->bigInteger('qty');                                  // thousandths of a unit, minus when it leaves
            $t->string('kind', 12);                                 // in, sale, return, void, adjust
            $t->string('ref_type', 20)->nullable();
            $t->unsignedBigInteger('ref_id')->nullable();
            $t->string('note', 200)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('members');
            $t->timestamp('created_at')->nullable();
            $t->index(['product_id', 'branch_id']);
        });

        Schema::create('bills', function (Blueprint $t) {
            $t->id();
            $t->uuid('uuid');
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('branch_id')->constrained();
            $t->unsignedBigInteger('number');
            $t->foreignId('customer_id')->nullable()->constrained();
            $t->foreignId('booking_id')->nullable()->constrained();
            $t->string('status', 8)->default('issued');             // issued or void; a bill is never deleted
            $t->date('day');
            $t->dateTime('issued_at');
            $t->unsignedBigInteger('list_total');                   // at the prices of the list
            $t->unsignedBigInteger('subtotal');
            $t->unsignedBigInteger('discount')->default(0);
            $t->string('discount_reason', 200)->nullable();
            $t->unsignedBigInteger('tips')->default(0);
            $t->unsignedBigInteger('total');                        // subtotal - discount; tips are not part of it
            $t->boolean('was_offline')->default(false);
            $t->foreignId('created_by')->constrained('members');
            $t->foreignId('voided_by')->nullable()->constrained('members');
            $t->dateTime('voided_at')->nullable();
            $t->string('void_reason', 200)->nullable();
            $t->timestamps();
            $t->unique(['salon_id', 'uuid']);
            $t->unique(['salon_id', 'number']);
            $t->index(['salon_id', 'day']);
        });
        Schema::create('bill_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('bill_id')->constrained();
            $t->string('kind', 8);                                  // service or product
            $t->foreignId('service_id')->nullable()->constrained();
            $t->foreignId('product_id')->nullable()->constrained();
            $t->string('name', 160);
            $t->unsignedInteger('qty')->default(1);
            $t->unsignedBigInteger('list_price')->nullable();
            $t->unsignedBigInteger('unit_price');
            $t->unsignedBigInteger('discount')->default(0);         // its part of the discount of the bill
            $t->unsignedBigInteger('total');                        // after discount
            $t->timestamps();
        });
        Schema::create('bill_item_member', function (Blueprint $t) {
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('bill_item_id')->constrained();
            $t->foreignId('member_id')->constrained();
            $t->unsignedInteger('share');                           // of 10,000
        });
        Schema::create('bill_tips', function (Blueprint $t) {
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('bill_id')->constrained();
            $t->foreignId('member_id')->constrained();
            $t->unsignedBigInteger('amount');
        });
        Schema::create('payments', function (Blueprint $t) {        // append-only; minus is money given back
            $t->id();
            $t->uuid('uuid');
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('branch_id')->constrained();
            $t->foreignId('customer_id')->nullable()->constrained();
            $t->foreignId('bill_id')->nullable()->constrained();
            $t->foreignId('booking_id')->nullable()->constrained();
            $t->string('kind', 10);                                 // bill, due, tip, advance, refund, void
            $t->string('method', 10);                               // cash, bkash, nagad, rocket, card, bank, advance
            $t->bigInteger('amount');
            $t->string('trx', 60)->nullable();
            $t->date('day');
            $t->string('note', 200)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('members');
            $t->timestamp('created_at')->nullable();
            $t->unique(['salon_id', 'uuid']);
            $t->index(['salon_id', 'day']);
        });
        Schema::create('refunds', function (Blueprint $t) {         // append-only
            $t->id();
            $t->uuid('uuid');
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('bill_id')->constrained();
            $t->foreignId('bill_item_id')->constrained();
            $t->unsignedInteger('qty')->default(0);
            $t->unsignedBigInteger('amount');
            $t->boolean('restocked')->default(false);
            $t->string('reason', 200);
            $t->date('day');
            $t->foreignId('created_by')->constrained('members');
            $t->timestamp('created_at')->nullable();
            $t->index(['salon_id', 'day']);
            $t->index(['salon_id', 'uuid']);
        });
        // What a customer paid before the service. A debt of the salon until it is used in a bill.
        Schema::create('advance_moves', function (Blueprint $t) {   // append-only
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('customer_id')->constrained();
            $t->foreignId('booking_id')->nullable()->constrained();
            $t->foreignId('bill_id')->nullable()->constrained();
            $t->bigInteger('amount');
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('deposits', function (Blueprint $t) {        // a TrxID a customer typed, until reception has checked it
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('booking_id')->constrained();
            $t->string('method', 10);
            $t->string('trx', 60);
            $t->unsignedBigInteger('amount');
            $t->string('status', 10)->default('waiting');           // waiting, accepted, refused
            $t->foreignId('checked_by')->nullable()->constrained('members');
            $t->dateTime('checked_at')->nullable();
            $t->timestamps();
            $t->unique(['salon_id', 'method', 'trx']);
        });
        Schema::create('ledger', function (Blueprint $t) {          // append-only double entry: the lines of one journal add up to zero
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('branch_id')->constrained();
            $t->uuid('journal')->index();
            $t->date('day');
            $t->string('account', 30);
            $t->bigInteger('amount');                               // plus is debit, minus is credit
            $t->string('ref_type', 20);
            $t->unsignedBigInteger('ref_id');
            $t->timestamp('created_at')->nullable();
            $t->index(['salon_id', 'day', 'account']);
            $t->index(['ref_type', 'ref_id']);
        });
        Schema::create('audits', function (Blueprint $t) {          // append-only
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('member_id')->nullable()->constrained()->nullOnDelete();
            $t->string('action', 40);
            $t->string('subject', 120)->nullable();
            $t->json('details')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->index(['salon_id', 'created_at']);
        });
        Schema::create('messages', function (Blueprint $t) {        // automatic messages: how many, by whom, at what cost
            $t->uuid('id')->primary();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->string('channel', 10);
            $t->string('event', 20);
            $t->string('address', 190);
            $t->text('body');
            $t->unsignedSmallInteger('parts')->default(1);
            $t->unsignedInteger('cost')->default(0);
            $t->string('state', 10);                                // queued, sent, failed, test
            $t->string('reason', 200)->nullable();
            $t->char('month', 7);
            $t->unsignedBigInteger('ref_id')->nullable();
            $t->timestamps();
            $t->index(['salon_id', 'channel', 'month']);
            $t->index(['state', 'created_at']);
        });
    }

    public function down(): void
    {
        foreach (['messages', 'audits', 'ledger', 'deposits', 'advance_moves', 'refunds', 'payments', 'bill_tips', 'bill_item_member', 'bill_items', 'bills', 'stock_moves', 'products', 'counters', 'tokens', 'waitlist',
            'busy_slots', 'time_blocks', 'booking_items', 'bookings', 'customers', 'places', 'member_service', 'service_prices', 'services', 'service_categories', 'logins', 'devices', 'members', 'branches', 'salons', 'platform_settings'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
