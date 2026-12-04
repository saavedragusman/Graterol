<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // BR-30 / BR-31 / BR-34 (DEC-02): abonos de clientes registrados en oficina, fuera del cierre de caja POS.
        Schema::create('customer_payments', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->foreignId('customer_id')->constrained('customers');
            $table->foreignId('payment_method_id')->constrained('payment_methods');
            $table->foreignId('user_id')->constrained('users');
            $table->string('status', 20)->default('confirmed');
            $table->char('currency', 3);
            $table->decimal('amount', 18, 2);
            $table->decimal('exchange_rate', 18, 2);
            $table->date('exchange_rate_date');
            $table->decimal('amount_usd', 18, 2);
            $table->decimal('amount_ves', 18, 2);
            $table->string('reference', 60)->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('paid_at');
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users');
            $table->text('void_reason')->nullable();
            $table->timestamps();

            $table->index(['customer_id', 'status', 'paid_at']);
        });

        // C9: suma exacta de aplicaciones = customer_payments.amount_usd.
        Schema::create('customer_payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_payment_id')->constrained('customer_payments')->cascadeOnDelete();
            $table->foreignId('sale_id')->constrained('sales');
            $table->decimal('amount_usd', 18, 2);
            $table->timestamps();

            $table->index(['sale_id', 'customer_payment_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_payment_allocations');
        Schema::dropIfExists('customer_payments');
    }
};
