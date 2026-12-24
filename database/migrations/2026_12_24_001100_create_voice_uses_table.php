<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // How often, for the limit and the bill of the AI company. What was said is never kept.
        Schema::create('voice_uses', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('salon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('member_id')->nullable()->constrained()->nullOnDelete();
            $t->string('month', 7);
            $t->string('model', 60);
            $t->unsignedInteger('tokens_in');
            $t->unsignedInteger('tokens_out');
            $t->timestamps();
            $t->index(['salon_id', 'month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('voice_uses');
    }
};
