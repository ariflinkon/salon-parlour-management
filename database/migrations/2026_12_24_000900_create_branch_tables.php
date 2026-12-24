<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Phase 5: several branches, goods between them, and notices for the owner. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('branches', function (Blueprint $t) {
            $t->string('address', 200)->nullable();
            $t->string('phone', 20)->nullable();
            $t->boolean('is_active')->default(true);
            $t->unsignedInteger('sort')->default(0);
        });
        Schema::table('logins', function (Blueprint $t) {
            $t->foreignId('branch_id')->nullable()->constrained();  // the branch the owner looks at; everybody else has their own
        });
        Schema::table('devices', function (Blueprint $t) {
            $t->foreignId('branch_id')->nullable()->constrained();  // the counter of which branch
        });
        Schema::create('stock_transfers', function (Blueprint $t) { // goods that went from one branch to another, with what they cost
            $t->id();
            $t->uuid('uuid');
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('from_branch');
            $t->unsignedBigInteger('to_branch');
            $t->foreignId('product_id')->constrained();
            $t->foreignId('batch_id')->constrained('stock_batches');
            $t->bigInteger('qty');
            $t->bigInteger('cost');
            $t->string('note', 200)->nullable();
            $t->foreignId('created_by')->nullable()->constrained('members');
            $t->timestamps();
            $t->unique(['salon_id', 'uuid']);
        });
        Schema::create('notices', function (Blueprint $t) {         // what the owner should know although nobody asked
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('branch_id')->nullable()->constrained();
            $t->string('kind', 20);
            $t->json('data');
            $t->foreignId('member_id')->nullable()->constrained();  // who did it
            $t->timestamp('read_at')->nullable();
            $t->timestamps();
            $t->index(['salon_id', 'id']);
        });
        Schema::create('push_subs', function (Blueprint $t) {       // a browser or phone that may be woken up
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('member_id')->constrained()->cascadeOnDelete();
            $t->char('hash', 64)->unique();
            $t->text('endpoint');
            $t->string('key', 200);
            $t->string('auth', 100);
            $t->timestamps();
        });
        foreach (DB::table('devices')->get(['id', 'salon_id']) as $device) {
            DB::table('devices')->where('id', $device->id)->update(['branch_id' => DB::table('branches')->where('salon_id', $device->salon_id)->min('id')]);
        }
    }

    public function down(): void
    {
        foreach (['push_subs', 'notices', 'stock_transfers'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('devices', fn (Blueprint $t) => $t->dropConstrainedForeignId('branch_id'));
        Schema::table('logins', fn (Blueprint $t) => $t->dropConstrainedForeignId('branch_id'));
        Schema::table('branches', fn (Blueprint $t) => $t->dropColumn(['address', 'phone', 'is_active', 'sort']));
    }
};
