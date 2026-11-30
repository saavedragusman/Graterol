<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            // BR-18 (DEC-02): código PLU para decodificar etiquetas EAN-13 de balanza.
            $table->string('plu_code', 20)->nullable()->unique()->after('name');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropUnique(['plu_code']);
            $table->dropColumn('plu_code');
        });
    }
};
