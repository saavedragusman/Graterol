<?php

declare(strict_types=1);

use App\Domain\Settings\Actions\DispatchOperationalNotificationAction;
use App\Domain\Settings\Models\Permission;
use App\Domain\Settings\Models\Role;
use App\Domain\Settings\PermissionKey;
use App\Models\User;
use App\Notifications\OperationalAlertNotification;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
});

// BR-14/BR-17 · S2: el buzón indexa la consulta caliente de deduplicación por
// `data->dedupe_key` y deja de repetir el prefijo que ya indexa `morphs()`.

/** @return list<string> */
function notificationIndexDefinitions(): array
{
    return DB::table('pg_indexes')
        ->where('schemaname', 'public')
        ->where('tablename', 'notifications')
        ->orderBy('indexname')
        ->pluck('indexdef')
        ->all();
}

function notificationIndexDefinition(string $indexName): array
{
    return DB::table('pg_indexes')
        ->where('schemaname', 'public')
        ->where('tablename', 'notifications')
        ->where('indexname', $indexName)
        ->pluck('indexdef')
        ->all();
}

/** Inserta volumen realista de notificaciones y refresca las estadísticas del planificador. */
function seedNotificationVolume(int $rows = 500): void
{
    $now = now();
    $payload = [];

    for ($i = 0; $i < $rows; $i++) {
        $payload[] = [
            'id' => (string) Str::uuid(),
            'type' => 'App\\Notifications\\OperationalAlertNotification',
            'notifiable_type' => User::class,
            'notifiable_id' => 1,
            'data' => json_encode(['format' => 'filament', 'dedupe_key' => "pending-receipt:{$i}"], JSON_THROW_ON_ERROR),
            'read_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    foreach (array_chunk($payload, 100) as $chunk) {
        DB::table('notifications')->insert($chunk);
    }

    DB::statement('ANALYZE notifications');
}

function explainNotificationDedupe(string $dedupeKey): string
{
    // En una base de prueba diminuta el planificador siempre prefiere un seq scan;
    // se desactiva para comprobar que el índice nuevo es aplicable a la consulta.
    DB::statement('SET LOCAL enable_seqscan = off');

    $plan = DB::select(
        "EXPLAIN SELECT 1 FROM notifications WHERE notifiable_type = ? AND notifiable_id = ? AND data->>'dedupe_key' = ?",
        [User::class, 1, $dedupeKey],
    );

    return implode("\n", array_map(static fn (object $row): string => (string) $row->{'QUERY PLAN'}, $plan));
}

it('indexes the hot dedupe lookup by data->dedupe_key and removes the redundant inbox index [S2]', function () {
    $defs = notificationIndexDefinitions();

    $dedupeIndex = notificationIndexDefinition('notifications_dedupe_key_idx');

    expect($dedupeIndex)->toHaveCount(1)
        ->and($dedupeIndex[0])->toContain("data ->> 'dedupe_key'");

    // `morphs()` ya cubre (notifiable_type, notifiable_id): el índice compuesto sobraba.
    expect(collect($defs)->contains(static fn (string $def): bool => str_contains($def, 'notifications_inbox_idx')))->toBeFalse()
        ->and(notificationIndexDefinition('notifications_notifiable_type_notifiable_id_index'))->toHaveCount(1);
});

it('plans the dedupe query through the new expression index with realistic volume [S2]', function () {
    seedNotificationVolume();

    $plan = explainNotificationDedupe('pending-receipt:42');

    expect($plan)->toContain('notifications_dedupe_key_idx');
});

it('keeps deduplicating notifications by dedupe_key after the index change [S2][BR-14]', function () {
    $role = Role::create(['name' => 'dedupe-role-'.uniqid()]);
    $role->permissions()->sync([Permission::where('name', PermissionKey::PurchasingReceive->value)->firstOrFail()->id]);

    $user = User::factory()->create(['is_active' => true]);
    $user->roles()->attach($role);

    $alert = new OperationalAlertNotification(
        title: 'Nueva recepción pendiente',
        body: 'Avícola Demo · Factura F-200',
        url: '/purchasing/receipts/200',
        tone: 'info',
        category: 'pending_receipt',
        dedupeKey: 'pending-receipt:200',
    );

    $action = app(DispatchOperationalNotificationAction::class);

    // Comportamiento previo preservado: mismo dedupe_key no duplica la notificación no leída.
    expect($action->execute([PermissionKey::PurchasingReceive], $alert))->toBe(1)
        ->and($action->execute([PermissionKey::PurchasingReceive], $alert))->toBe(0)
        ->and($user->unreadNotifications()->count())->toBe(1)
        ->and($action->markReadByDedupeKey('pending-receipt:200'))->toBe(1);
});
