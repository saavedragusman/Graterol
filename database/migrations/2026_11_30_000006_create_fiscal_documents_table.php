<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // BR-25 / C7: registro de factura y n.º de control del talonario manual, listo para FiscalGateway (M8).
        Schema::create('fiscal_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_id')->constrained('sales');
            $table->string('document_type', 30)->default('manual_invoice');
            $table->string('status', 30)->default('registered');
            $table->string('invoice_number', 40);
            $table->string('control_number', 40);
            $table->boolean('is_duplicate_number')->default(false);
            $table->boolean('is_contingency')->default(false);
            $table->timestamp('issued_at');
            $table->foreignId('registered_by')->constrained('users');
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users');
            $table->text('void_reason')->nullable();
            $table->string('external_reference', 100)->nullable()->unique();
            $table->jsonb('payload_snapshot')->nullable();
            $table->timestamps();

            $table->index('invoice_number');
            $table->index('control_number');
            $table->index(['sale_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fiscal_documents');
    }
};
