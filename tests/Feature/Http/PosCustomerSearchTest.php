<?php

declare(strict_types=1);

use App\Domain\Sales\Enums\CustomerType;
use App\Domain\Sales\Models\Customer;
use App\Domain\Settings\Models\Role;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('searches active customers by name or document from the POS endpoint [BR-23][BR-29]', function () {
    (new RolePermissionSeeder)->run();

    $cashier = User::factory()->create();
    $cashier->roles()->attach(Role::where('name', 'cajero')->first());

    $butcher = User::factory()->create();
    $butcher->roles()->attach(Role::where('name', 'carnicero')->first());

    $target = Customer::create([
        'type' => CustomerType::Taxpayer,
        'document_id' => 'J-40998877-1',
        'name' => 'Zuliana Carnicería Especial',
        'is_active' => true,
        'credit_authorized' => true,
        'credit_limit_usd' => '300.00',
        'credit_term_days' => 15,
    ]);

    Customer::create([
        'type' => CustomerType::FinalConsumer,
        'document_id' => 'V-19000111',
        'name' => 'Zuliana Inactivo',
        'is_active' => false,
    ]);

    $this->actingAs($cashier->fresh())
        ->getJson('/pos/customers/search?q=Zuliana')
        ->assertOk()
        ->assertJsonCount(1, 'customers')
        ->assertJsonPath('customers.0.id', $target->id)
        ->assertJsonPath('customers.0.document_id', 'J-40998877-1')
        ->assertJsonPath('customers.0.credit_authorized', true);

    $this->actingAs($cashier->fresh())
        ->getJson('/pos/customers/search?q=40998877')
        ->assertOk()
        ->assertJsonCount(1, 'customers')
        ->assertJsonPath('customers.0.id', $target->id);

    $this->actingAs($butcher->fresh())
        ->getJson('/pos/customers/search?q=Zuliana')
        ->assertForbidden();
});
