<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->uuid('client_uuid')->unique();
            $table->foreignId('cash_session_id')->constrained('cash_sessions');
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('customer_id')->nullable()->constrained('customers');
            $table->string('price_list', 20)->default('detail');
            // Costura para M5b (cuentas por cobrar): en M5 siempre es 'cash'.
            $table->string('payment_condition', 20)->default('cash');
            $table->string('status', 20)->default('confirmed');
            $table->char('currency', 3)->default('VES');
            $table->decimal('exchange_rate', 18, 2);
            $table->date('exchange_rate_date')->nullable();

            // BR-24 / BR-20: totales por alícuota, IGTF y totales finales (C9: 2 decimales exactos).
            $table->decimal('exempt_subtotal_ves', 18, 2)->default(0);
            $table->decimal('exempt_subtotal_usd', 18, 2)->default(0);
            $table->decimal('taxable_subtotal_ves', 18, 2)->default(0);
            $table->decimal('taxable_subtotal_usd', 18, 2)->default(0);
            $table->decimal('tax_total_ves', 18, 2)->default(0);
            $table->decimal('tax_total_usd', 18, 2)->default(0);
            $table->jsonb('tax_breakdown')->nullable();
            $table->decimal('igtf_rate', 5, 2)->default(0);
            $table->decimal('igtf_base_ves', 18, 2)->default(0);
            $table->decimal('igtf_amount_ves', 18, 2)->default(0);
            $table->decimal('igtf_amount_usd', 18, 2)->default(0);
            $table->decimal('total_ves', 18, 2);
            $table->decimal('total_usd', 18, 2);
            $table->decimal('total_cost', 18, 2)->default(0);

            // BR-19 (DEC-05): pagos y vuelto en la moneda elegida.
            $table->decimal('paid_total_ves', 18, 2)->default(0);
            $table->decimal('change_amount', 18, 2)->default(0);
            $table->char('change_currency', 3)->nullable();
            $table->foreignId('change_payment_method_id')->nullable()->constrained('payment_methods');
            $table->decimal('change_equivalent_ves', 18, 2)->default(0);
            $table->decimal('change_equivalent_usd', 18, 2)->default(0);

            // BR-26 / C5: trazabilidad de venta offline, discrepancias y faltante de stock.
            $table->boolean('created_offline')->default(false);
            $table->timestamp('sold_at');
            $table->timestamp('synced_at')->nullable();
            $table->boolean('has_sync_discrepancy')->default(false);
            $table->jsonb('sync_discrepancy_details')->nullable();
            $table->boolean('needs_inventory_adjustment')->default(false);

            // C12 / C15: anulación (nunca borrado físico).
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users');
            $table->text('void_reason')->nullable();
            $table->timestamps();

            $table->index(['cash_session_id', 'status']);
            $table->index('sold_at');
            $table->index('has_sync_discrepancy');
            $table->index('needs_inventory_adjustment');
        });

        Schema::create('sale_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_id')->constrained('sales')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products');
            $table->string('product_name_snapshot', 180);
            $table->string('unit', 10);
            $table->decimal('quantity', 12, 3);
            $table->decimal('unit_price_usd', 18, 4);
            $table->decimal('unit_price_ves', 18, 4);
            $table->decimal('tax_rate', 5, 2)->default(0);
            $table->boolean('is_tax_exempt')->default(true);
            $table->decimal('line_subtotal_ves', 18, 2);
            $table->decimal('line_subtotal_usd', 18, 2);
            $table->decimal('cost_total', 18, 2)->default(0);
            $table->string('scale_barcode', 32)->nullable();
            $table->timestamps();

            $table->index(['sale_id', 'product_id']);
        });

        Schema::create('sale_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_id')->constrained('sales')->cascadeOnDelete();
            $table->foreignId('payment_method_id')->constrained('payment_methods');
            $table->char('currency', 3);
            $table->decimal('amount', 18, 2);
            $table->decimal('exchange_rate', 18, 2);
            $table->decimal('equivalent_ves', 18, 2);
            $table->decimal('equivalent_usd', 18, 2);
            $table->boolean('applies_igtf')->default(false);
            $table->string('reference', 60)->nullable();
            $table->timestamps();

            $table->index(['sale_id', 'payment_method_id']);
        });

        // DEC-09 (A): devoluciones parciales o totales (sales.return).
        Schema::create('sale_returns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_id')->constrained('sales');
            $table->foreignId('user_id')->constrained('users');
            $table->text('reason');
            $table->decimal('total_ves', 18, 2);
            $table->decimal('total_usd', 18, 2);
            $table->decimal('exchange_rate', 18, 2);
            $table->timestamp('returned_at');
            $table->timestamps();

            $table->index(['sale_id', 'returned_at']);
        });

        Schema::create('sale_return_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_return_id')->constrained('sale_returns')->cascadeOnDelete();
            $table->foreignId('sale_line_id')->constrained('sale_lines');
            $table->foreignId('product_id')->constrained('products');
            $table->decimal('quantity', 12, 3);
            $table->boolean('restock')->default(true);
            $table->decimal('amount_ves', 18, 2);
            $table->decimal('amount_usd', 18, 2);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_return_lines');
        Schema::dropIfExists('sale_returns');
        Schema::dropIfExists('sale_payments');
        Schema::dropIfExists('sale_lines');
        Schema::dropIfExists('sales');
    }
};
