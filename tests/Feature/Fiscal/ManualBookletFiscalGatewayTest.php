<?php

declare(strict_types=1);

use App\Domain\Fiscal\Actions\RegisterManualInvoiceAction;
use App\Domain\Fiscal\Enums\FiscalDocumentStatus;
use App\Domain\Fiscal\Gateways\ManualBookletFiscalGateway;
use App\Domain\Sales\Models\CashSession;
use App\Domain\Sales\Models\Sale;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function makeMinimalSale(User $user, string $code): Sale
{
    $session = CashSession::first() ?? CashSession::create([
        'user_id' => $user->id,
        'status' => 'open',
        'opened_at' => now(),
    ]);

    return Sale::create([
        'code' => $code,
        'client_uuid' => (string) Str::uuid(),
        'cash_session_id' => $session->id,
        'user_id' => $user->id,
        'price_list' => 'detail',
        'payment_condition' => 'cash',
        'status' => 'confirmed',
        'currency' => 'VES',
        'exchange_rate' => '200.00',
        'total_ves' => '1000.00',
        'total_usd' => '5.00',
        'paid_total_ves' => '1000.00',
        'sold_at' => now(),
    ]);
}

it('registers manual invoice and control numbers and flags duplicates without blocking [BR-25][C7]', function () {
    $user = User::factory()->create();
    $sale1 = makeMinimalSale($user, 'V-0001');
    $sale2 = makeMinimalSale($user, 'V-0002');

    $action = new RegisterManualInvoiceAction(new ManualBookletFiscalGateway);

    $doc1 = $action->execute($sale1, '0001245', '00-001245', $user->id, CarbonImmutable::parse('2026-11-30 14:00:00', 'UTC'));
    expect($doc1->is_duplicate_number)->toBeFalse()
        ->and($doc1->is_contingency)->toBeFalse()
        ->and($doc1->status)->toBe(FiscalDocumentStatus::Registered);

    // Número repetido: alerta (is_duplicate_number = true) sin bloquear.
    $doc2 = $action->execute($sale2, '0001245', '00-001246', $user->id, CarbonImmutable::parse('2026-11-30 14:05:00', 'UTC'));
    expect($doc2->is_duplicate_number)->toBeTrue()
        ->and($doc2->invoice_number)->toBe('0001245');
});

it('marks manual invoices as contingency formats after 2027-04-18 America/Caracas [BR-25]', function () {
    $user = User::factory()->create();
    $saleOnDeadline = makeMinimalSale($user, 'V-0003');
    $saleAfterDeadline = makeMinimalSale($user, 'V-0004');

    $action = new RegisterManualInvoiceAction(new ManualBookletFiscalGateway);

    // 18-abr-2027 23:30 Caracas (todavía vigente el facturero manual).
    $onDeadline = $action->execute(
        $saleOnDeadline,
        '0002001',
        '00-002001',
        $user->id,
        CarbonImmutable::parse('2027-04-18 23:30:00', 'America/Caracas')->utc(),
    );
    expect($onDeadline->is_contingency)->toBeFalse();

    // 19-abr-2027 00:05 Caracas (después del 18-abr-2027: solo formatos de contingencia).
    $afterDeadline = $action->execute(
        $saleAfterDeadline,
        '0002002',
        '00-002002',
        $user->id,
        CarbonImmutable::parse('2027-04-19 00:05:00', 'America/Caracas')->utc(),
    );
    expect($afterDeadline->is_contingency)->toBeTrue();
});
