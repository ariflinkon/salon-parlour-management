<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('push_subs', function (Blueprint $t): void {
            $t->string('kind', 8)->default('web');                              // web, fcm (Android) or apns (iPhone)
            $t->foreignId('device_id')->nullable()->constrained()->cascadeOnDelete();   // a device that is thrown out hears nothing more
            $t->string('key', 200)->nullable()->change();
            $t->string('auth', 100)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('push_subs', function (Blueprint $t): void {
            $t->dropConstrainedForeignId('device_id');
            $t->dropColumn('kind');
        });
    }
};
