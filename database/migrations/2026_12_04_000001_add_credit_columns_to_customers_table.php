<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // BR-29 / DEC-06 (A): autorización de crédito, límite opcional en USD y días de plazo.
        Schema::table('customers', function (Blueprint $table) {
            $table->boolean('credit_authorized')->default(false)->after('is_active');
            $table->decimal('credit_limit_usd', 18, 2)->nullable()->after('credit_authorized');
            $table->unsignedSmallInteger('credit_term_days')->default(0)->after('credit_limit_usd');

            $table->index('credit_authorized');
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropIndex(['credit_authorized']);
            $table->dropColumn(['credit_authorized', 'credit_limit_usd', 'credit_term_days']);
        });
    }
};
