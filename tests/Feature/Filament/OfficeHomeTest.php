<?php

declare(strict_types=1);

use App\Domain\Purchasing\Models\Purchase;
use App\Domain\Purchasing\Models\Supplier;
use App\Domain\Settings\Actions\UpdateSettingsAction;
use App\Domain\Settings\CompanySettings;
use App\Domain\Settings\Models\Role;
use App\Models\User;
use App\Support\HomeGreeting;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

// Inicio de la oficina (d-dashboard.html): saludo y fecha en Caracas (C13), sin tarjetas de Filament.

function homeAdmin(): User
{
    (new RolePermissionSeeder)->run();
    $user = User::factory()->create();
    $user->roles()->attach(Role::where('name', 'administrador')->first());

    return $user->fresh();
}

it('greets by the Caracas hour', function (string $utc, string $greeting) {
    expect(HomeGreeting::greeting(Carbon::parse($utc, 'UTC')))->toBe($greeting);
})->with([
    'morning' => ['2026-11-09 12:00:00', 'Buenos días'],   // 8:00 a. m.
    'afternoon' => ['2026-11-09 18:00:00', 'Buenas tardes'], // 2:00 p. m.
    'night' => ['2026-11-10 01:30:00', 'Buenas noches'],   // 9:30 p. m. del 9
]);

it('writes the date in Spanish in Caracas time', function () {
    expect(HomeGreeting::dateLine(Carbon::parse('2026-11-10 02:00:00', 'UTC')))
        ->toBe('Lunes 9 de noviembre de 2026'); // 10:00 p. m. del lunes 9 en Caracas (UTC-4)
});

it('shows a clean Inicio with greeting and date, without the Filament cards', function () {
    Carbon::setTestNow('2026-11-09 12:00:00');

    $this->actingAs(homeAdmin())
        ->get('/admin')
        ->assertOk()
        ->assertSee('Inicio')
        ->assertSee('Buenos días')
        ->assertSee('Lunes 9 de noviembre de 2026')
        ->assertDontSee('Bienvenida/o')
        ->assertDontSee('Documentación')
        ->assertDontSee('Escritorio');
});

it('labels the navigation entries in Spanish sentence case', function () {
    $this->actingAs(homeAdmin())
        ->get('/admin')
        ->assertSee('Órdenes de despiece')
        ->assertSee('Plantillas de despiece')
        ->assertDontSee('Órdenes De Despiece')
        ->assertDontSee('Plantillas De Despiece');
});

it('shows the configured subtitle next to the logo and hides it when empty [C6]', function () {
    $this->actingAs(homeAdmin())->get('/admin')->assertDontSee('erp-brand-subtitle', false);

    app(UpdateSettingsAction::class)->execute([CompanySettings::SUBTITLE => 'Sede Demo'], null);

    $this->actingAs(homeAdmin())->get('/admin')->assertSee('Sede Demo');
});

it('stores, trims and clears the subtitle with audit [C6][C15]', function () {
    $action = app(UpdateSettingsAction::class);
    $action->execute([CompanySettings::SUBTITLE => '  Sede Demo  '], null);
    expect(app(CompanySettings::class)->subtitle())->toBe('Sede Demo');

    $action->execute([CompanySettings::SUBTITLE => ''], null);
    expect(app(CompanySettings::class)->subtitle())->toBeNull();

    expect(fn () => $action->execute([CompanySettings::SUBTITLE => str_repeat('a', 101)], null))
        ->toThrow(InvalidArgumentException::class);
});

it('adds only the first name of the logged user to the greeting', function (string $name, string $expected) {
    expect(HomeGreeting::greeting(Carbon::parse('2026-11-09 12:00:00', 'UTC'), $name))->toBe($expected);
})->with([
    'full name' => ['María José Pérez', 'Buenos días, María'],
    'extra spaces' => ['  Ana   Gómez ', 'Buenos días, Ana'],
    'lowercase login' => ['gusman', 'Buenos días, Gusman'],
    'blank name' => ['   ', 'Buenos días'],
]);

it('greets the logged user by first name on the Inicio page', function () {
    Carbon::setTestNow('2026-11-09 12:00:00');
    $user = homeAdmin();
    $user->update(['name' => 'Luis Alberto Rojas']);

    $this->actingAs($user->fresh())->get('/admin')->assertSee('Buenos días, Luis')->assertDontSee('Buenos días, Luis Alberto');
});

it('shows PWA operational links in the sidebar according to each user policy [BR-03][C14]', function () {
    (new RolePermissionSeeder)->run();

    $butcher = User::factory()->create();
    $butcher->roles()->attach(Role::where('name', 'carnicero')->first());

    $this->actingAs($butcher->fresh())
        ->get('/admin')
        ->assertOk()
        ->assertSee('Despiece (piso)')
        ->assertSee('/butchery/orders')
        ->assertSee('Recepción con pesaje')
        ->assertSee('/purchasing/receipts')
        ->assertDontSee('Abrir POS');

    $cashier = User::factory()->create();
    $cashier->roles()->attach(Role::where('name', 'cajero')->first());

    $this->actingAs($cashier->fresh())
        ->get('/admin')
        ->assertOk()
        ->assertSee('Abrir POS')
        ->assertSee('/pos')
        ->assertDontSee('Despiece (piso)')
        ->assertDontSee('Recepción con pesaje');
});

it('shows pending receipts count in Inicio and sidebar badge only for users with receive permission [BR-06][C14]', function () {
    (new RolePermissionSeeder)->run();

    $supplier = Supplier::factory()->create();

    Purchase::create([
        'supplier_id' => $supplier->id,
        'supplier_invoice_number' => 'F-1001',
        'supplier_invoice_date' => now()->toDateString(),
        'currency' => 'USD',
        'exchange_rate' => '85.50',
        'status' => 'draft',
    ]);
    Purchase::create([
        'supplier_id' => $supplier->id,
        'supplier_invoice_number' => 'F-1002',
        'supplier_invoice_date' => now()->toDateString(),
        'currency' => 'USD',
        'exchange_rate' => '85.50',
        'status' => 'draft',
    ]);
    Purchase::create([
        'supplier_id' => $supplier->id,
        'supplier_invoice_number' => 'F-1003',
        'supplier_invoice_date' => now()->toDateString(),
        'currency' => 'USD',
        'exchange_rate' => '85.50',
        'status' => 'received',
    ]);

    $butcher = User::factory()->create();
    $butcher->roles()->attach(Role::where('name', 'carnicero')->first());

    $this->actingAs($butcher->fresh())
        ->get('/admin')
        ->assertOk()
        ->assertSee('Recepciones pendientes')
        ->assertSee('2 compras listas para pesar')
        ->assertSee('/purchasing/receipts');

    $admin = homeAdmin();
    $this->actingAs($admin)
        ->get('/admin')
        ->assertOk()
        ->assertSee('Recepciones pendientes')
        ->assertSee('2 compras listas para pesar');

    $cashier = User::factory()->create();
    $cashier->roles()->attach(Role::where('name', 'cajero')->first());

    $this->actingAs($cashier->fresh())
        ->get('/admin')
        ->assertOk()
        ->assertDontSee('Recepciones pendientes')
        ->assertDontSee('2 compras listas para pesar');

    Purchase::where('status', 'draft')->update(['status' => 'received']);

    $this->actingAs($butcher->fresh())
        ->get('/admin')
        ->assertOk()
        ->assertSee('Recepciones pendientes')
        ->assertSee('No hay compras pendientes de pesar');
});
