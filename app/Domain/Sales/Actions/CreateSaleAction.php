<?php

declare(strict_types=1);

namespace App\Domain\Sales\Actions;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\PriceList;
use App\Domain\Fiscal\Actions\RegisterManualInvoiceAction;
use App\Domain\Inventory\Actions\ConsumeStockFefoAction;
use App\Domain\Inventory\MovementType;
use App\Domain\Sales\Data\CalculatedSale;
use App\Domain\Sales\Data\CreateSaleResult;
use App\Domain\Sales\Data\SaleLineInput;
use App\Domain\Sales\Data\SalePaymentInput;
use App\Domain\Sales\Enums\CashSessionStatus;
use App\Domain\Sales\Enums\CustomerType;
use App\Domain\Sales\Enums\PaymentCondition;
use App\Domain\Sales\Enums\SaleStatus;
use App\Domain\Sales\Exceptions\CreditLimitExceededException;
use App\Domain\Sales\Models\CashSession;
use App\Domain\Sales\Models\Customer;
use App\Domain\Sales\Models\Sale;
use App\Domain\Sales\Models\SaleLine;
use App\Domain\Sales\Models\SalePayment;
use App\Domain\Sales\Queries\CustomerReceivablesQuery;
use App\Domain\Sales\Services\SaleCalculator;
use App\Domain\Settings\CompanySettings;
use App\Domain\Settings\Models\AuditLog;
use App\Domain\Settings\Models\ExchangeRate;
use App\Domain\Settings\Models\PaymentMethod;
use App\Domain\Settings\PermissionKey;
use App\Models\User;
use App\Support\DisplayTimezone;
use App\Support\ValueObjects\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * BR-18 a BR-26 / BR-29 / BR-32 / C5 / C11 / C15: registra una venta (contado online/offline o crédito online).
 *
 * - Idempotencia estricta por `client_uuid` (BR-26): nunca duplica venta ni kardex.
 * - Autoridad en servidor (C5): recalcula precios, tasa BCV, impuestos, IGTF, vuelto y saldo de crédito.
 * - Si viene offline y difiere de los totales provisionales, registra `has_sync_discrepancy = true`
 *   y el detalle exacto en `sync_discrepancy_details` sin detener la caja.
 */
class CreateSaleAction
{
    /**
     * DEC-09 (enmendada el 2026-12-04): tolerancia de reloj para `sold_at`. Un POS con el reloj
     * ligeramente adelantado no debe bloquear la venta, pero una fecha manipulada con horas de
     * ventaja sí se rechaza.
     */
    private const SOLD_AT_CLOCK_TOLERANCE_MINUTES = 5;

    /**
     * DEC-09 (enmendada el 2026-12-04): antigüedad máxima de `sold_at` medida contra el reloj UTC del
     * servidor. Sustituye a la cota inferior del último cierre de caja, que dependía del turno de otro
     * cajero y rechazaba la sincronización legítima de una venta hecha sin conexión (BR-26).
     */
    private const SOLD_AT_MAX_AGE_DAYS = 7;

    public function __construct(
        private readonly SaleCalculator $calculator,
        private readonly ConsumeStockFefoAction $consumeStock,
        private readonly RegisterManualInvoiceAction $registerManualInvoice,
        private readonly UpsertCustomerAction $upsertCustomer,
        private readonly CompanySettings $settings,
        private readonly CustomerReceivablesQuery $receivables = new CustomerReceivablesQuery,
    ) {}

    /**
     * @param  array{
     *     client_uuid?: string|null,
     *     cash_session_id?: int|null,
     *     customer_id?: int|null,
     *     customer?: array{type: string, document_id: string, name: string, phone?: ?string, address?: ?string}|null,
     *     price_list?: string|null,
     *     payment_condition?: string|null,
     *     credit_override?: array{approved?: bool, email?: ?string, password?: ?string, reason?: ?string}|null,
     *     lines: list<array{product_id: int, quantity: string, scale_barcode?: ?string}>,
     *     payments?: list<array{payment_method_id: int, amount: string, reference?: ?string}>|null,
     *     change_currency?: string|null,
     *     change_payment_method_id?: int|null,
     *     invoice_number?: string|null,
     *     control_number?: string|null,
     *     created_offline?: bool,
     *     sold_at?: string|null,
     *     provisional?: array{exchange_rate?: ?string, total_ves?: ?string, total_usd?: ?string, line_prices?: array<int, string>}|null,
     * }  $data
     */
    public function execute(array $data, int $userId): CreateSaleResult
    {
        $clientUuid = isset($data['client_uuid']) && trim((string) $data['client_uuid']) !== ''
            ? strtolower(trim((string) $data['client_uuid']))
            : (string) Str::uuid();

        if (! Str::isUuid($clientUuid)) {
            throw new InvalidArgumentException('El identificador único de venta (client_uuid) es inválido.');
        }

        $createdOffline = (bool) ($data['created_offline'] ?? false);
        $paymentCondition = PaymentCondition::tryFrom((string) ($data['payment_condition'] ?? PaymentCondition::Cash->value))
            ?? throw new InvalidArgumentException('Condición de pago inválida.');

        if ($paymentCondition === PaymentCondition::Credit && $createdOffline) {
            throw new InvalidArgumentException('Las ventas a crédito requieren conexión a internet; sin internet solo se vende de contado.');
        }

        $actor = User::find($userId);
        if ($paymentCondition === PaymentCondition::Credit && ($actor === null || ! $actor->hasPermission(PermissionKey::SalesCreditSell->value))) {
            throw new RuntimeException('No tiene permiso para realizar ventas a crédito.');
        }

        $priceList = PriceList::tryFrom((string) ($data['price_list'] ?? PriceList::Detail->value))
            ?? PriceList::Detail;

        $invoiceNumber = isset($data['invoice_number']) ? trim((string) $data['invoice_number']) : '';
        $controlNumber = isset($data['control_number']) ? trim((string) $data['control_number']) : '';
        $hasInvoiceInput = $invoiceNumber !== '' || $controlNumber !== '';

        if ($hasInvoiceInput && ($invoiceNumber === '' || $controlNumber === '')) {
            throw new InvalidArgumentException('Si registra factura manual debe indicar ambos campos: n.º de factura y n.º de control.');
        }

        if (! $createdOffline && $this->settings->requireManualInvoiceOnSale() && ! $hasInvoiceInput) {
            throw new InvalidArgumentException('La configuración actual exige registrar el n.º de factura y de control del talonario.');
        }

        return DB::transaction(function () use (
            $data,
            $userId,
            $actor,
            $clientUuid,
            $createdOffline,
            $paymentCondition,
            $priceList,
            $invoiceNumber,
            $controlNumber,
            $hasInvoiceInput,
        ): CreateSaleResult {
            // BR-26 / C11: advisory lock transaccional por client_uuid evita race condition en INSERT concurrente.
            DB::statement('SELECT pg_advisory_xact_lock(hashtext(?))', [$clientUuid]);

            $existing = Sale::query()
                ->where('client_uuid', $clientUuid)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                return new CreateSaleResult(
                    sale: $existing->load(['lines', 'payments.paymentMethod', 'customer', 'fiscalDocument', 'user']),
                    wasDuplicate: true,
                    fiscalDocument: $existing->fiscalDocument,
                );
            }

            $cashSession = $this->resolveCashSession($data['cash_session_id'] ?? null, $userId);
            $exchangeRateModel = ExchangeRate::current();

            if ($exchangeRateModel === null) {
                throw new RuntimeException('No hay una tasa BCV registrada vigente. Registre la tasa antes de vender.');
            }

            $rateStr = (string) $exchangeRateModel->rate;
            $rateDate = $exchangeRateModel->effective_at->toDateString();

            $customerId = $this->resolveCustomerId($data);

            /** @var Customer $customer */
            $customer = Customer::query()
                ->whereKey($customerId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($paymentCondition === PaymentCondition::Credit) {
                if (! $customer->is_active) {
                    throw new InvalidArgumentException('El cliente seleccionado está inactivo y no puede comprar a crédito.');
                }

                if (! $customer->credit_authorized || $customer->credit_term_days < 1) {
                    throw new InvalidArgumentException('El cliente seleccionado no está autorizado para comprar a crédito.');
                }
            }

            $lineInputs = $this->buildLineInputs($data['lines'], $priceList);
            $paymentInputs = $this->buildPaymentInputs($data['payments'] ?? []);

            $changeCurrency = isset($data['change_currency']) && trim((string) $data['change_currency']) !== ''
                ? strtoupper(trim((string) $data['change_currency']))
                : 'VES';

            $changeMethodId = $this->resolveChangePaymentMethodId(
                $data['change_payment_method_id'] ?? null,
                $changeCurrency,
            );

            $calculated = $this->calculator->calculate(
                exchangeRate: $rateStr,
                lines: $lineInputs,
                payments: $paymentInputs,
                igtfEnabled: $this->settings->igtfEnabled(),
                igtfRate: $this->settings->igtfRate(),
                changeCurrency: $changeCurrency,
                changePaymentMethodId: $changeMethodId,
                // Online contado exige pagos >= total; offline nunca se pierde; crédito valida en SaleCalculator.
                validatePayments: ! $createdOffline && $paymentCondition === PaymentCondition::Cash,
                paymentCondition: $paymentCondition,
            );

            if ($createdOffline && $calculated->payments === []) {
                throw new InvalidArgumentException('La venta offline debe incluir al menos un pago.');
            }

            if (
                ! $createdOffline
                && $paymentCondition === PaymentCondition::Cash
                && $calculated->changeEquivalentVes->compareTo(Money::zero()) > 0
                && $calculated->changePaymentMethodId === null
            ) {
                throw new InvalidArgumentException(
                    "No existe un método de pago en efectivo activo para entregar vuelto en {$changeCurrency}."
                );
            }

            $soldAt = isset($data['sold_at']) && trim((string) $data['sold_at']) !== ''
                ? CarbonImmutable::parse((string) $data['sold_at'])->utc()
                : CarbonImmutable::now('UTC');

            $this->assertSoldAtIsAllowed($soldAt);

            $creditDueAt = null;
            $overrideApprover = null;
            $overrideReason = null;
            $overrideAuditBefore = null;
            $overrideAuditAfter = null;

            if ($paymentCondition === PaymentCondition::Credit) {
                $creditDueAt = $soldAt
                    ->setTimezone(DisplayTimezone::CARACAS)
                    ->addDays($customer->credit_term_days)
                    ->toDateString();

                if ($customer->credit_limit_usd !== null) {
                    $currentBalance = $this->receivables->balanceForCustomer($customer->id);
                    $limit = Money::fromString((string) $customer->credit_limit_usd);
                    $projected = $currentBalance->add($calculated->creditAmountUsd);

                    if ($projected->compareTo($limit) > 0) {
                        $overrideData = is_array($data['credit_override'] ?? null) ? $data['credit_override'] : null;

                        if ($overrideData === null || ! ((bool) ($overrideData['approved'] ?? false))) {
                            throw new CreditLimitExceededException(
                                currentBalanceUsd: $currentBalance,
                                creditLimitUsd: $limit,
                                projectedBalanceUsd: $projected,
                                excessUsd: $projected->sub($limit),
                            );
                        }

                        $overrideApprover = $this->resolveOverrideApprover($actor, $overrideData);
                        $rawReason = isset($overrideData['reason']) ? trim((string) $overrideData['reason']) : '';
                        $overrideReason = $rawReason !== '' ? $rawReason : 'Autorización de exceso de límite';
                        $overrideAuditBefore = [
                            'current_balance_usd' => $currentBalance->toInternalString(),
                            'credit_limit_usd' => $limit->toInternalString(),
                        ];
                        $overrideAuditAfter = [
                            'credit_amount_usd' => $calculated->creditAmountUsd->toInternalString(),
                            'projected_balance_usd' => $projected->toInternalString(),
                        ];
                    }
                }
            }

            $discrepancy = $this->detectDiscrepancy($createdOffline, $data['provisional'] ?? null, $calculated);

            $saleCode = $this->nextSaleCode();

            $sale = Sale::create([
                'code' => $saleCode,
                'client_uuid' => $clientUuid,
                'cash_session_id' => $cashSession->id,
                'user_id' => $userId,
                'customer_id' => $customerId,
                'price_list' => $priceList->value,
                'payment_condition' => $paymentCondition->value,
                'status' => SaleStatus::Confirmed,
                'currency' => 'VES',
                'exchange_rate' => $calculated->exchangeRate,
                'exchange_rate_date' => $rateDate,
                'exempt_subtotal_ves' => $calculated->exemptSubtotalVes->toInternalString(),
                'exempt_subtotal_usd' => $calculated->exemptSubtotalUsd->toInternalString(),
                'taxable_subtotal_ves' => $calculated->taxableSubtotalVes->toInternalString(),
                'taxable_subtotal_usd' => $calculated->taxableSubtotalUsd->toInternalString(),
                'tax_total_ves' => $calculated->taxTotalVes->toInternalString(),
                'tax_total_usd' => $calculated->taxTotalUsd->toInternalString(),
                'tax_breakdown' => $calculated->taxBreakdown,
                'igtf_rate' => $calculated->igtfRate,
                'igtf_base_ves' => $calculated->igtfBaseVes->toInternalString(),
                'igtf_amount_ves' => $calculated->igtfAmountVes->toInternalString(),
                'igtf_amount_usd' => $calculated->igtfAmountUsd->toInternalString(),
                'total_ves' => $calculated->totalVes->toInternalString(),
                'total_usd' => $calculated->totalUsd->toInternalString(),
                'total_cost' => '0.00',
                'credit_amount_usd' => $calculated->creditAmountUsd->toInternalString(),
                'credit_due_at' => $creditDueAt,
                'credit_override_by' => $overrideApprover?->id,
                'credit_override_reason' => $overrideReason,
                'paid_total_ves' => $calculated->paidTotalVes->toInternalString(),
                'change_amount' => $calculated->changeAmount->toInternalString(),
                'change_currency' => $calculated->changeCurrency,
                'change_payment_method_id' => $calculated->changePaymentMethodId,
                'change_equivalent_ves' => $calculated->changeEquivalentVes->toInternalString(),
                'change_equivalent_usd' => $calculated->changeEquivalentUsd->toInternalString(),
                'created_offline' => $createdOffline,
                'sold_at' => $soldAt,
                'synced_at' => $createdOffline ? CarbonImmutable::now('UTC') : null,
                'has_sync_discrepancy' => $discrepancy !== null,
                'sync_discrepancy_details' => $discrepancy,
                'needs_inventory_adjustment' => false,
            ]);

            $totalCost = Money::zero();
            $needsAdjustment = false;

            foreach ($calculated->lines as $line) {
                $consumption = $this->consumeStock->execute(
                    productId: $line->productId,
                    kg: $line->quantity,
                    type: MovementType::SaleOut,
                    referenceType: 'sale',
                    referenceId: $sale->id,
                    userId: $userId,
                    reason: "Venta {$sale->code}",
                    allowForceForOffline: $createdOffline,
                );

                $totalCost = $totalCost->add($consumption->totalCost);

                if ($consumption->needsInventoryAdjustment) {
                    $needsAdjustment = true;
                }

                SaleLine::create([
                    'sale_id' => $sale->id,
                    'product_id' => $line->productId,
                    'product_name_snapshot' => $line->productName,
                    'unit' => $line->unit,
                    'quantity' => $line->quantity,
                    'unit_price_usd' => $line->unitPriceUsd->toStorageString(),
                    'unit_price_ves' => $line->unitPriceVes->toStorageString(),
                    'tax_rate' => $line->taxRate,
                    'is_tax_exempt' => $line->isTaxExempt,
                    'line_subtotal_ves' => $line->lineSubtotalVes->toInternalString(),
                    'line_subtotal_usd' => $line->lineSubtotalUsd->toInternalString(),
                    'cost_total' => $consumption->totalCost->toInternalString(),
                    'scale_barcode' => $line->scaleBarcode,
                ]);
            }

            $sale->forceFill([
                'total_cost' => $totalCost->toInternalString(),
                'needs_inventory_adjustment' => $needsAdjustment,
            ])->save();

            foreach ($calculated->payments as $payment) {
                SalePayment::create([
                    'sale_id' => $sale->id,
                    'payment_method_id' => $payment->paymentMethodId,
                    'currency' => $payment->currency,
                    'amount' => $payment->amount->toInternalString(),
                    'exchange_rate' => $calculated->exchangeRate,
                    'equivalent_ves' => $payment->equivalentVes->toInternalString(),
                    'equivalent_usd' => $payment->equivalentUsd->toInternalString(),
                    'applies_igtf' => $payment->appliesIgtf,
                    'reference' => $payment->reference,
                ]);
            }

            $fiscalDocument = null;

            if ($hasInvoiceInput) {
                $fiscalDocument = $this->registerManualInvoice->execute(
                    sale: $sale,
                    invoiceNumber: $invoiceNumber,
                    controlNumber: $controlNumber,
                    userId: $userId,
                    issuedAt: $soldAt,
                );
            }

            if ($overrideApprover !== null) {
                AuditLog::create([
                    'auditable_type' => 'sale',
                    'auditable_id' => $sale->id,
                    'action' => 'credit_limit_overridden',
                    'user_id' => $overrideApprover->id,
                    'reason' => mb_substr($overrideReason, 0, 255),
                    'before' => $overrideAuditBefore,
                    'after' => $overrideAuditAfter,
                ]);
            }

            return new CreateSaleResult(
                sale: $sale->load(['lines', 'payments.paymentMethod', 'customer', 'fiscalDocument', 'user']),
                wasDuplicate: false,
                fiscalDocument: $fiscalDocument,
            );
        });
    }

    /**
     * BR-32 / DEC-01 (A): verifica permiso de aprobación del usuario actual o credenciales
     * activas del supervisor que autoriza el exceso de límite de crédito.
     *
     * @param  array<string, mixed>  $overrideData
     */
    private function resolveOverrideApprover(?User $actor, array $overrideData): User
    {
        $email = isset($overrideData['email']) ? mb_strtolower(trim((string) $overrideData['email'])) : '';
        $password = isset($overrideData['password']) ? (string) $overrideData['password'] : '';

        if ($email === '' && $password === '' && $actor !== null && $actor->is_active && $actor->hasPermission(PermissionKey::SalesCreditOverride->value)) {
            return $actor;
        }

        if ($email === '' || $password === '') {
            throw new RuntimeException('Debe indicar el correo y la contraseña de un usuario autorizado para aprobar el exceso de límite.');
        }

        $approver = User::query()
            ->whereRaw('lower(email) = ?', [$email])
            ->where('is_active', true)
            ->first();

        if ($approver === null || ! Hash::check($password, $approver->password) || ! $approver->hasPermission(PermissionKey::SalesCreditOverride->value)) {
            throw new RuntimeException('Credenciales inválidas o el usuario no tiene permiso para autorizar excesos de límite de crédito.');
        }

        return $approver;
    }

    private function resolveCashSession(?int $cashSessionId, int $userId): CashSession
    {
        if ($cashSessionId !== null) {
            // Bloquea la fila para serializar con CloseCashSessionAction (evita ventas en caja ya cerrada).
            $session = CashSession::query()
                ->whereKey($cashSessionId)
                ->where('user_id', $userId)
                ->lockForUpdate()
                ->first();

            if ($session !== null && $session->isOpen()) {
                return $session;
            }
        }

        $openSession = CashSession::query()
            ->where('user_id', $userId)
            ->where('status', CashSessionStatus::Open->value)
            ->lockForUpdate()
            ->first();

        if ($openSession === null || ! $openSession->isOpen()) {
            throw new RuntimeException('Debe abrir una sesión de caja antes de registrar ventas.');
        }

        return $openSession;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolveCustomerId(array $data): int
    {
        if (isset($data['customer_id'])) {
            $customer = Customer::find((int) $data['customer_id']);

            if ($customer === null) {
                throw new InvalidArgumentException('El cliente seleccionado no existe.');
            }

            return $customer->id;
        }

        if (isset($data['customer']) && is_array($data['customer'])) {
            $type = CustomerType::tryFrom((string) ($data['customer']['type'] ?? ''));

            if ($type === null) {
                throw new InvalidArgumentException('Tipo de cliente inválido.');
            }

            $normalizedDoc = UpsertCustomerAction::normalizeDocument($type, (string) ($data['customer']['document_id'] ?? ''));
            $existing = Customer::where('document_id', $normalizedDoc)->first();

            if ($existing !== null) {
                return $existing->id;
            }

            $created = $this->upsertCustomer->execute([
                'type' => $type,
                'document_id' => $normalizedDoc,
                'name' => (string) ($data['customer']['name'] ?? ''),
                'phone' => isset($data['customer']['phone']) ? (string) $data['customer']['phone'] : null,
                'address' => isset($data['customer']['address']) ? (string) $data['customer']['address'] : null,
            ]);

            return $created->id;
        }

        throw new InvalidArgumentException('Debe seleccionar o registrar un cliente antes de confirmar la venta.');
    }

    /**
     * @param  list<array{product_id: int, quantity: string, scale_barcode?: ?string}>  $rawLines
     * @return list<SaleLineInput>
     */
    private function buildLineInputs(array $rawLines, PriceList $priceList): array
    {
        if ($rawLines === []) {
            throw new InvalidArgumentException('La venta debe incluir al menos un producto.');
        }

        $productIds = array_values(array_unique(array_map(fn (array $line): int => (int) $line['product_id'], $rawLines)));

        $products = Product::query()
            ->with('prices')
            ->whereIn('id', $productIds)
            ->get()
            ->keyBy('id');

        $inputs = [];

        foreach ($rawLines as $rawLine) {
            /** @var Product|null $product */
            $product = $products->get((int) $rawLine['product_id']);

            if ($product === null || ! $product->active) {
                throw new InvalidArgumentException('Uno de los productos seleccionados no existe o está inactivo.');
            }

            $price = $product->prices->firstWhere('price_list', $priceList->value)
                ?? $product->prices->firstWhere('price_list', PriceList::Detail->value);

            if ($price === null) {
                throw new InvalidArgumentException("El producto {$product->name} no tiene un precio configurado.");
            }

            $inputs[] = new SaleLineInput(
                productId: $product->id,
                productName: $product->name,
                unit: $product->unit,
                quantity: (string) $rawLine['quantity'],
                unitPrice: (string) $price->amount,
                priceCurrency: (string) $price->currency,
                taxRate: (string) $product->tax_rate,
                isTaxExempt: $product->is_tax_exempt,
                scaleBarcode: isset($rawLine['scale_barcode']) && trim((string) $rawLine['scale_barcode']) !== ''
                    ? trim((string) $rawLine['scale_barcode'])
                    : null,
            );
        }

        return $inputs;
    }

    /**
     * @param  list<array{payment_method_id: int, amount: string, reference?: ?string}>  $rawPayments
     * @return list<SalePaymentInput>
     */
    private function buildPaymentInputs(array $rawPayments): array
    {
        $methodIds = array_values(array_unique(array_map(fn (array $p): int => (int) $p['payment_method_id'], $rawPayments)));

        $methods = PaymentMethod::query()
            ->whereIn('id', $methodIds)
            ->get()
            ->keyBy('id');

        $inputs = [];

        foreach ($rawPayments as $rawPayment) {
            /** @var PaymentMethod|null $method */
            $method = $methods->get((int) $rawPayment['payment_method_id']);

            if ($method === null || ! $method->is_active) {
                throw new InvalidArgumentException('Uno de los métodos de pago seleccionados no está activo.');
            }

            $reference = isset($rawPayment['reference']) && trim((string) $rawPayment['reference']) !== ''
                ? trim((string) $rawPayment['reference'])
                : null;

            if ($method->requires_reference && $reference === null) {
                throw new InvalidArgumentException("El método de pago {$method->name} requiere número de referencia.");
            }

            $inputs[] = new SalePaymentInput(
                paymentMethodId: $method->id,
                currency: $method->currency,
                amount: (string) $rawPayment['amount'],
                appliesIgtf: $method->applies_igtf,
                reference: $reference,
            );
        }

        return $inputs;
    }

    private function resolveChangePaymentMethodId(?int $requestedMethodId, string $changeCurrency): ?int
    {
        if ($requestedMethodId !== null) {
            $method = PaymentMethod::find($requestedMethodId);

            if ($method !== null && $method->currency === $changeCurrency) {
                return $method->id;
            }
        }

        $cashMethod = PaymentMethod::query()
            ->where('currency', $changeCurrency)
            ->where('is_cash', true)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->first();

        return $cashMethod?->id;
    }

    /**
     * @param  array{exchange_rate?: ?string, total_ves?: ?string, total_usd?: ?string, line_prices?: array<int, string>}|null  $provisional
     * @return array<string, mixed>|null
     */
    private function detectDiscrepancy(bool $createdOffline, ?array $provisional, CalculatedSale $calculated): ?array
    {
        if (! $createdOffline) {
            return null;
        }

        $diffs = [];

        if ($provisional !== null) {
            if (isset($provisional['exchange_rate']) && (string) $provisional['exchange_rate'] !== $calculated->exchangeRate) {
                $diffs['exchange_rate'] = [
                    'offline' => (string) $provisional['exchange_rate'],
                    'server' => $calculated->exchangeRate,
                ];
            }

            if (isset($provisional['total_ves']) && (string) $provisional['total_ves'] !== $calculated->totalVes->toInternalString()) {
                $diffs['total_ves'] = [
                    'offline' => (string) $provisional['total_ves'],
                    'server' => $calculated->totalVes->toInternalString(),
                ];
            }

            if (isset($provisional['total_usd']) && (string) $provisional['total_usd'] !== $calculated->totalUsd->toInternalString()) {
                $diffs['total_usd'] = [
                    'offline' => (string) $provisional['total_usd'],
                    'server' => $calculated->totalUsd->toInternalString(),
                ];
            }
        }

        if ($calculated->paidTotalVes->compareTo($calculated->totalVes) < 0) {
            $diffs['payment_shortfall_ves'] = $calculated->totalVes->sub($calculated->paidTotalVes)->toInternalString();
        }

        return $diffs === [] ? null : $diffs;
    }

    /**
     * DEC-09 (enmendada el 2026-12-04): `sold_at` lo elige el cliente y de él se derivan `credit_due_at`
     * y la antigüedad de la deuda, así que la ventana aceptada es acotada por arriba (futuro con
     * tolerancia de reloj) y por abajo (antigüedad máxima de 7 días). La cota inferior no depende del
     * último cierre de caja: una venta hecha sin conexión puede sincronizarse después del cierre y
     * BR-26 exige aceptarla.
     */
    private function assertSoldAtIsAllowed(CarbonImmutable $soldAt): void
    {
        $now = CarbonImmutable::now('UTC');
        $latestAllowed = $now->addMinutes(self::SOLD_AT_CLOCK_TOLERANCE_MINUTES);

        if ($soldAt->greaterThan($latestAllowed)) {
            throw new InvalidArgumentException('La fecha de la venta no puede ser futura. Verifique la fecha y la hora del equipo y vuelva a intentarlo.');
        }

        $oldestAllowed = $now->subDays(self::SOLD_AT_MAX_AGE_DAYS);

        if ($soldAt->lessThan($oldestAllowed)) {
            throw new InvalidArgumentException('La fecha de la venta no puede tener más de '.self::SOLD_AT_MAX_AGE_DAYS.' días de antigüedad. Verifique la fecha y la hora del equipo y vuelva a intentarlo.');
        }
    }

    private function nextSaleCode(): string
    {
        // DEC-08 (A): advisory lock transaccional por recurso de correlativo. Serializa el cálculo
        // de max(id) + 1 sin bloquear los INSERT/UPDATE concurrentes de la tabla `sales`.
        DB::statement('SELECT pg_advisory_xact_lock(hashtext(?))', ['sales:code']);
        $nextId = ((int) Sale::query()->max('id')) + 1;

        return 'V-'.str_pad((string) $nextId, 4, '0', STR_PAD_LEFT);
    }
}
