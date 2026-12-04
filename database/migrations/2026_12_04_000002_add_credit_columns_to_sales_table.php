<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // BR-29 / BR-30 / BR-32 / DEC-01 (A): monto financiado en USD, vencimiento y autorización de exceso.
        Schema::table('sales', function (Blueprint $table) {
            $table->decimal('credit_amount_usd', 18, 2)->default(0)->after('total_cost');
            $table->date('credit_due_at')->nullable()->after('credit_amount_usd');
            $table->foreignId('credit_override_by')->nullable()->after('credit_due_at')->constrained('users');
            $table->text('credit_override_reason')->nullable()->after('credit_override_by');

            $table->index(['customer_id', 'payment_condition', 'status'], 'sales_customer_credit_status_index');
            $table->index('credit_due_at');
        });
    }

    public function down(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->dropIndex('sales_customer_credit_status_index');
            $table->dropIndex(['credit_due_at']);
            $table->dropConstrainedForeignId('credit_override_by');
            $table->dropColumn(['credit_amount_usd', 'credit_due_at', 'credit_override_reason']);
        });
    }
};
