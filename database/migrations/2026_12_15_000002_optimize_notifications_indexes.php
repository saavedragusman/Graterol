<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S2: el buzón de notificaciones necesita un índice para la consulta caliente
 * de deduplicación (`data->>'dedupe_key'`) y ya no necesita `notifications_inbox_idx`,
 * que repite el prefijo (notifiable_type, notifiable_id) que crea `morphs()`.
 * La migración original no se edita (AGENTS §6): los cambios van aquí.
 */
return new class extends Migration
{
    private const string DEDUPE_INDEX = 'notifications_dedupe_key_idx';

    private const string INBOX_INDEX = 'notifications_inbox_idx';

    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table): void {
            $table->dropIndex(self::INBOX_INDEX);
        });

        // Laravel no expone índices de expresión en Blueprint: el predicado real
        // que compila `where('data->dedupe_key', ...)` en PostgreSQL es `data ->> 'dedupe_key'`.
        DB::statement(
            'CREATE INDEX '.self::DEDUPE_INDEX." ON notifications ((data->>'dedupe_key'))"
        );
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS '.self::DEDUPE_INDEX);

        Schema::table('notifications', function (Blueprint $table): void {
            // Migración inversa: reconstruye el índice compuesto tal como lo creó 2026_12_15_000001.
            $table->index(['notifiable_type', 'notifiable_id', 'read_at', 'created_at'], self::INBOX_INDEX);
        });
    }
};
