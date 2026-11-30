<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // BR-21 (DEC-08): una sola sesión abierta por usuario a la vez.
        Schema::create('cash_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users');
            $table->string('status', 20)->default('open');
            $table->timestamp('opened_at');
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users');
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index('opened_at');
        });

        DB::statement("CREATE UNIQUE INDEX cash_sessions_one_open_per_user_idx ON cash_sessions (user_id) WHERE status = 'open'");

        Schema::create('cash_session_counts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cash_session_id')->constrained('cash_sessions')->cascadeOnDelete();
            $table->foreignId('payment_method_id')->constrained('payment_methods');
            $table->char('currency', 3);
            $table->decimal('opening_amount', 18, 2)->default(0);
            $table->decimal('expected_amount', 18, 2)->default(0);
            $table->decimal('counted_amount', 18, 2)->nullable();
            $table->decimal('difference_amount', 18, 2)->nullable();
            $table->timestamps();

            $table->unique(['cash_session_id', 'payment_method_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_session_counts');
        DB::statement('DROP INDEX IF EXISTS cash_sessions_one_open_per_user_idx');
        Schema::dropIfExists('cash_sessions');
    }
};
