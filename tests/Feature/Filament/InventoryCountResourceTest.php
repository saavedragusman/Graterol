<?php

declare(strict_types=1);

use App\Domain\Catalog\ProductType;
use App\Domain\Inventory\Actions\CancelInventoryCountAction;
use App\Domain\Inventory\Actions\ConfirmInventoryCountAction;
use App\Domain\Inventory\Actions\OpenInventoryCountAction;
use App\Domain\Inventory\Actions\RegisterCountedWeightAction;
use App\Domain\Inventory\Models\InventoryCount;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Inventory\MovementType;
use App\Domain\Inventory\Queries\StockBalance;
use App\Domain\Settings\Models\AuditLog;
use App\Filament\Pages\Inventory;
use App\Filament\Resources\InventoryCountResource;
use App\Filament\Resources\InventoryCountResource\Pages\CreateInventoryCount;
use App\Filament\Resources\InventoryCountResource\Pages\ListInventoryCounts;
use App\Filament\Resources\InventoryCountResource\Pages\ViewInventoryCount;
use App\Models\User;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

require_once __DIR__.'/Support/inventoryScreenHelpers.php';

uses(RefreshDatabase::class);

// M4 4.4 · BR-16, C12, C14, C15: recurso «Conteos físicos». Hoy = 23/11/2026.

beforeEach(fn () => Carbon::setTestNow('2026-11-23 15:00:00'));
afterEach(fn () => Carbon::setTestNow());

/** Dos lotes con saldo (100 kg y 40 kg) y una sesión en borrador que los incluye. */
function invCountSession(User $by): array
{
    $a = invScreenLot('L-0001', 'Pollo entero', ProductType::RawMaterial, '100.000', '95.00', '0.9500');
    $b = invScreenLot('L-0002', 'Costilla', ProductType::Derived, '40.000', '160.00', '4.0000');
    $count = (new OpenInventoryCountAction)->execute([$a->id, $b->id], $by->id, 'Cierre de mes');

    return [$count, $a, $b];
}

/** Documento del formulario de creación, parseado como lo haría el navegador. */
function invScreenCreateDocument($test): DOMXPath
{
    $html = $test->get(InventoryCountResource::getUrl('create'))->assertOk()->getContent();
    $document = new DOMDocument;
    $previousErrors = libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">'.$html);
    libxml_clear_errors();
    libxml_use_internal_errors($previousErrors);

    return new DOMXPath($document);
}

/** Lista de clases de un nodo, para afirmar sobre los tokens de estilo. */
function invScreenClasses(?DOMNode $node): array
{
    if (! $node instanceof DOMElement) {
        return [];
    }

    return preg_split('/\s+/', trim($node->getAttribute('class'))) ?: [];
}

function invWeigh(InventoryCount $count, int $batchId, string $kg, int $responsibleId, int $userId): void
{
    $line = $count->lines()->where('batch_id', $batchId)->firstOrFail();
    (new RegisterCountedWeightAction)->execute($line->id, $kg, $responsibleId, $userId);
}

function invViewCount(InventoryCount $count)
{
    return Livewire::test(ViewInventoryCount::class, ['record' => $count->getRouteKey()]);
}

it('gives the administrador the resource and the physical count button, under Inventario [BR-16][C14]', function () {
    invScreenUser('administrador');

    expect(InventoryCountResource::canViewAny())->toBeTrue()
        ->and(InventoryCountResource::getNavigationLabel())->toBe('Conteos físicos')
        ->and(InventoryCountResource::getNavigationGroup())->toBe('Inventario')
        ->and(invScreenNavigationLabels())->toContain('Conteos físicos');
    $this->get(InventoryCountResource::getUrl('index'))->assertOk();
    Livewire::test(Inventory::class)->assertActionVisible('physicalCount');
});

it('denies inventory.view only and hides the entry points [BR-16][C14]', function () {
    invViewOnlyUser();

    expect(InventoryCountResource::canViewAny())->toBeFalse()
        ->and(invScreenNavigationLabels())->toContain('Inventario')->not->toContain('Conteos físicos');
    Livewire::test(ListInventoryCounts::class)->assertForbidden();
    Livewire::test(CreateInventoryCount::class)->assertForbidden();
    Livewire::test(Inventory::class)->assertOk()->assertActionHidden('physicalCount');
});

it('denies users without any inventory permission [C14]', function () {
    $user = invScreenUser('carnicero');
    $count = InventoryCount::factory()->create();

    Livewire::test(ListInventoryCounts::class)->assertForbidden();
    Livewire::test(ViewInventoryCount::class, ['record' => $count->getRouteKey()])->assertForbidden();
    expect(invScreenNavigationLabels())->not->toContain('Conteos físicos')
        ->and($user->fresh())->not->toBeNull();
});

it('lists the sessions with code, status badge, lines, creator and Caracas date [BR-16][C13]', function () {
    $admin = invScreenUser('administrador');
    [$draft] = invCountSession($admin);
    $confirmed = InventoryCount::factory()->confirmed()->create(['created_by' => $admin->id, 'created_at' => '2026-11-20 02:30:00']);
    $cancelled = InventoryCount::factory()->cancelled()->create();

    Livewire::test(ListInventoryCounts::class)
        ->assertOk()
        ->assertCanSeeTableRecords([$draft, $confirmed, $cancelled])
        ->assertTableColumnStateSet('code', $draft->code, $draft)
        ->assertTableColumnFormattedStateSet('status', 'Borrador', $draft)
        ->assertTableColumnFormattedStateSet('status', 'Confirmado', $confirmed)
        ->assertTableColumnFormattedStateSet('status', 'Descartado', $cancelled)
        ->assertTableColumnStateSet('lines_count', 2, $draft)
        ->assertTableColumnStateSet('createdBy.name', $admin->name, $draft)
        // 20/11 02:30 UTC = 19/11 22:30 en Caracas (C13).
        ->assertTableColumnFormattedStateSet('created_at', '19/11/2026 22:30', $confirmed);
});

it('opens a session with all lots that have balance by default and optional notes [BR-16]', function () {
    $admin = invScreenUser('administrador');
    $a = invScreenLot('L-0001', 'Pollo entero', ProductType::RawMaterial, '100.000', '95.00', '0.9500');
    $b = invScreenLot('L-0002', 'Costilla', ProductType::Derived, '40.000', '160.00', '4.0000');
    $empty = invScreenLot('L-0006', 'Jamón', ProductType::Resale, '4.000', '8.00', '2.0000');
    invScreenMove($empty, MovementType::SaleOut, '-4.000', '-8.00', '2.0000', '2026-11-10 15:00:00');

    Livewire::test(CreateInventoryCount::class)
        ->assertFormSet(['batch_ids' => [$a->id, $b->id]])
        ->fillForm(['notes' => 'Cierre de mes'])
        ->call('create')
        ->assertHasNoFormErrors();

    $count = InventoryCount::sole();

    expect($count->status)->toBe('draft')
        ->and($count->code)->toBe('C-0001')
        ->and($count->notes)->toBe('Cierre de mes')
        ->and($count->created_by)->toBe($admin->id)
        ->and($count->lines()->pluck('batch_id')->sort()->values()->all())->toBe([$a->id, $b->id])
        ->and(InventoryMovement::where('type', MovementType::CountAdjustment->value)->count())->toBe(0);
});

it('renders one selectable card per batch with balance, with its code, product and balance [BR-16]', function () {
    invScreenUser('administrador');
    $a = invScreenLot('L-0001', 'Pollo entero', ProductType::RawMaterial, '1200.500', '1140.48', '0.9501');
    $b = invScreenLot('L-0002', 'Costilla', ProductType::Derived, '40.000', '160.00', '4.0000');
    $empty = invScreenLot('L-0006', 'Jamón', ProductType::Resale, '4.000', '8.00', '2.0000');
    invScreenMove($empty, MovementType::SaleOut, '-4.000', '-8.00', '2.0000', '2026-11-10 15:00:00');

    $component = Livewire::test(CreateInventoryCount::class)
        ->assertOk()
        ->assertSee('Pollo entero')
        ->assertSee('L-0001')
        // Br-01: kg con 2 decimales si el tercero es 0 y formato es-VE.
        ->assertSee('1.200,50 kg')
        ->assertSee('Costilla')
        ->assertSee('L-0002')
        ->assertSee('40,00 kg')
        // Un lote sin saldo no se ofrece.
        ->assertDontSee('L-0006')
        ->assertDontSee('Jamón')
        // Gancho de la tarjeta: la casilla escribe el estado `batch_ids` que lee la Action.
        ->assertSeeHtml('wire:model="data.batch_ids"')
        ->assertSeeHtml('value="'.$a->id.'"')
        ->assertSeeHtml('value="'.$b->id.'"');

    expect(substr_count($component->html(), 'data-batch-checkbox'))->toBe(2);
});

it('shows bulk actions, a search box and the helper note above the batch grid [BR-16]', function () {
    invScreenUser('administrador');
    invScreenLot('L-0001', 'Pollo entero', ProductType::RawMaterial, '100.000', '95.00', '0.9500');

    $component = Livewire::test(CreateInventoryCount::class)
        ->assertOk()
        ->assertSee('Marcar todos')
        ->assertSee('Desmarcar todos')
        ->assertSee('Buscar lote por código o producto')
        ->assertSee('Por defecto, todos los lotes con saldo. Quite los que no vaya a pesar.')
        ->assertSee('Ningún lote coincide con la búsqueda.')
        ->assertSeeHtml('data-batch-search')
        ->assertSeeHtml('placeholder="Buscar por código de lote o producto"')
        ->assertSeeHtml('data-batch-grid');

    invScreenExpectInOrder($component, [
        'Marcar todos',
        'Desmarcar todos',
        'Buscar lote por código o producto',
        'Por defecto, todos los lotes con saldo.',
        'Pollo entero',
    ]);
});

it('renders the batch picker as well-formed markup without leaking Alpine source [BR-16]', function () {
    invScreenUser('administrador');
    invScreenLot('L-0001', 'Pollo entero', ProductType::RawMaterial, '100.000', '95.00', '0.9500');
    invScreenLot('L-0002', 'Costilla', ProductType::Derived, '40.000', '160.00', '4.0000');

    $html = $this->get(InventoryCountResource::getUrl('create'))->assertOk()->getContent();

    // Se parsea el HTML como lo haría el navegador: un atributo roto deja de ser atributo.
    $document = new DOMDocument;
    $previousErrors = libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">'.$html);
    libxml_clear_errors();
    libxml_use_internal_errors($previousErrors);

    $xpath = new DOMXPath($document);

    // 1. Exactamente un selector de lotes en la página.
    $pickers = $xpath->query('//*[@data-batch-picker]');
    expect($pickers->length)->toBe(1);

    $picker = $pickers->item(0);

    // 2. El estado de Alpine vive en un único `x-data` completo: acciones en bloque y búsqueda.
    expect($picker->hasAttribute('x-data'))->toBeTrue();
    $xData = $picker->getAttribute('x-data');
    expect($xData)->toContain('setAll(checked)')
        ->toContain('matches(index)')
        ->toContain('dispatchEvent(new Event(');

    // 3. Ningún resto de JavaScript quedó como nombre de atributo (síntoma del HTML roto).
    $leakedAttributes = [];
    foreach ($picker->attributes as $attribute) {
        if ($attribute->name === 'x-data') {
            continue;
        }

        if (preg_match('/[\[\](){}]|=>|querySelectorAll|dispatchEvent|checkbox/', $attribute->name) === 1) {
            $leakedAttributes[] = $attribute->name;
        }
    }
    expect($leakedAttributes)->toBe([]);

    // 4. La rejilla de tarjetas cuelga del selector.
    expect($xpath->query('.//*[@data-batch-grid]', $picker)->length)->toBe(1);

    // 5. El texto visible no filtra JavaScript que debía quedar dentro del atributo.
    //    Se excluyen script y style: sus contenidos no son texto visible para la persona.
    $visibleText = '';
    foreach ($xpath->query('//body//text()[not(ancestor::script) and not(ancestor::style)]') as $node) {
        $visibleText .= $node->nodeValue;
    }
    expect($visibleText)->not->toContain('querySelectorAll')
        ->not->toContain('dispatchEvent');
});

it('paints a selected card green over a constant 2 px frame and keeps the brand checkbox [BR-16]', function () {
    invScreenUser('administrador');
    invScreenLot('L-0001', 'Pollo entero', ProductType::RawMaterial, '100.000', '95.00', '0.9500');

    $xpath = invScreenCreateDocument($this);
    $card = $xpath->query('//*[@data-batch-grid]//label')->item(0);

    expect($card)->not->toBeNull();
    $classes = invScreenClasses($card);

    // Marco constante de 2 px en los dos estados: la tarjeta no salta 1 px al tocarla.
    expect($classes)->toContain('border-2')
        ->toContain('rounded-2xl')
        // Sin marcar: superficie `surface` y borde `line` (§2.1).
        ->toContain('border-line')
        ->toContain('bg-surface')
        // Marcada: fondo `success-soft` y borde `success` (§2.1; decisión del humano, §4.5.3).
        ->toContain('has-[:checked]:border-success')
        ->toContain('has-[:checked]:bg-success-soft')
        // Hover de la tarjeta sin marcar: borde `success`.
        ->toContain('hover:border-success');

    // El visto sigue en `brand`: rojo oscuro sobre el verde, como la referencia.
    $checkbox = $xpath->query('.//*[@data-batch-checkbox]', $card)->item(0);
    expect($checkbox)->not->toBeNull();
    expect(invScreenClasses($checkbox))->toContain('accent-brand');

    // La selección ya no se pinta con el borde de marca (§4.5.3).
    expect($classes)->not->toContain('has-[:checked]:border-brand')
        ->not->toContain('has-[:checked]:border-2');

    // Píldora del código: `canvas` + `ink-muted` sin marcar; `surface` + `success` marcada.
    $code = $xpath->query('.//*[@data-batch-code]', $card)->item(0);
    expect($code)->not->toBeNull();
    expect(invScreenClasses($code))->toContain('bg-canvas')
        ->toContain('text-ink-muted')
        ->toContain('group-has-[:checked]:bg-surface')
        ->toContain('group-has-[:checked]:text-success')
        ->not->toContain('group-has-[:checked]:bg-brand-soft')
        ->not->toContain('group-has-[:checked]:text-brand');
});

it('scales the card type, the bulk buttons and the search field for phone and tablet [BR-16]', function () {
    invScreenUser('administrador');
    invScreenLot('L-0001', 'Pollo entero', ProductType::RawMaterial, '100.000', '95.00', '0.9500');

    $xpath = invScreenCreateDocument($this);
    $card = $xpath->query('//*[@data-batch-grid]//label')->item(0);
    $code = $xpath->query('.//*[@data-batch-code]', $card)->item(0);
    $product = $xpath->query('.//*[@data-batch-product]', $card)->item(0);
    $balance = $xpath->query('.//*[@data-batch-balance]', $card)->item(0);

    expect($product)->not->toBeNull()
        ->and($balance)->not->toBeNull();

    // Nombre del producto y saldo: `text-lg` en móvil/tableta y `text-base` desde `md:`.
    foreach ([$product, $balance] as $element) {
        $classes = invScreenClasses($element);
        expect($classes)->toContain('text-lg')
            ->toContain('md:text-base');
    }

    // El nombre se trunca; el saldo y el código nunca (una línea por tarjeta).
    expect(invScreenClasses($product))->toContain('truncate');
    expect(invScreenClasses($balance))->toContain('tabular-nums')
        ->toContain('whitespace-nowrap')
        ->not->toContain('truncate');
    // Código: un paso más grande en móvil que el `text-xs` anterior.
    expect(invScreenClasses($code))->toContain('text-sm')
        ->toContain('md:text-xs')
        ->toContain('whitespace-nowrap')
        ->toContain('tabular-nums');

    // Acciones en bloque: 48 px en móvil (mínimo 44) y 14 px de texto, 44 px desde `md:`.
    $bulk = $xpath->query('//*[@data-batch-bulk]');
    expect($bulk->length)->toBe(2);
    foreach ($bulk as $button) {
        $classes = invScreenClasses($button);
        expect($classes)->toContain('min-h-12')
            ->toContain('md:min-h-11')
            ->toContain('text-base')
            ->toContain('md:text-sm');
    }

    // Búsqueda: 48 px en móvil y 44 px desde `md:`, con 16 px de texto (evita el zoom de iOS).
    $search = $xpath->query('//*[@data-batch-search]')->item(0);
    expect($search)->not->toBeNull();
    expect(invScreenClasses($search))->toContain('min-h-12')
        ->toContain('md:min-h-11')
        ->toContain('text-base');
});

it('shows a Spanish empty state when no batch has balance [BR-16]', function () {
    invScreenUser('administrador');

    Livewire::test(CreateInventoryCount::class)
        ->assertOk()
        ->assertSee('No hay lotes con saldo para contar')
        ->assertDontSee('Marcar todos');
});

it('opens a session with only the chosen lots and refuses an empty choice [BR-16]', function () {
    invScreenUser('administrador');
    $a = invScreenLot('L-0001', 'Pollo entero', ProductType::RawMaterial, '100.000', '95.00', '0.9500');
    invScreenLot('L-0002', 'Costilla', ProductType::Derived, '40.000', '160.00', '4.0000');

    Livewire::test(CreateInventoryCount::class)
        ->fillForm(['batch_ids' => []])
        ->call('create')
        ->assertHasFormErrors(['batch_ids'])
        ->assertSee('Elija al menos un lote para contar.');
    expect(InventoryCount::count())->toBe(0)
        ->and(InventoryMovement::where('type', MovementType::CountAdjustment->value)->count())->toBe(0);

    Livewire::test(CreateInventoryCount::class)
        ->fillForm(['batch_ids' => [$a->id]])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(InventoryCount::sole()->lines()->pluck('batch_id')->all())->toBe([$a->id]);
});

it('weighs a line with its responsible and shows system balance and difference [BR-16][DEC-05]', function () {
    $admin = invScreenUser('administrador');
    [$count, $a, $b] = invCountSession($admin);
    $butcher = User::factory()->create();
    $lineA = $count->lines()->where('batch_id', $a->id)->first();
    $lineB = $count->lines()->where('batch_id', $b->id)->first();

    invViewCount($count)
        ->assertTableColumnFormattedStateSet('system', '100,00', $lineA)
        ->assertTableColumnFormattedStateSet('difference_kg', 'Sin pesar', $lineA)
        ->callTableAction('weigh', $lineA, ['counted_kg' => '95.500', 'responsible_user_id' => $butcher->id])
        ->assertHasNoTableActionErrors()
        ->assertNotified('Peso registrado')
        ->assertTableColumnFormattedStateSet('counted_weight_kg', '95,50', $lineA)
        ->assertTableColumnFormattedStateSet('difference_kg', '-4,50', $lineA)
        ->assertTableColumnFormattedStateSet('system', '100,00', $lineA)
        ->callTableAction('weigh', $lineB, ['counted_kg' => '41.250', 'responsible_user_id' => $admin->id])
        ->assertTableColumnFormattedStateSet('difference_kg', '+1,25', $lineB)
        ->assertSee('2 de 2 lotes pesados');

    $lineA->refresh();

    expect((string) $lineA->difference_kg)->toBe('-4.500')
        ->and($lineA->responsible_user_id)->toBe($butcher->id)
        ->and($lineA->counted_by)->toBe($admin->id)
        // Pesar no escribe nada en el kardex (BR-16: solo al confirmar).
        ->and(InventoryMovement::where('type', MovementType::CountAdjustment->value)->count())->toBe(0);
});

it('preselects the connected user as responsible in the weigh modal [DEC-05]', function () {
    $admin = invScreenUser('administrador');
    [$count, $a] = invCountSession($admin);
    $line = $count->lines()->where('batch_id', $a->id)->first();

    invViewCount($count)
        ->mountTableAction('weigh', $line)
        ->assertTableActionDataSet(['responsible_user_id' => $admin->id]);
});

it('rejects invalid weights without changing the line [BR-16]', function (string $kg) {
    $admin = invScreenUser('administrador');
    [$count, $a] = invCountSession($admin);
    $line = $count->lines()->where('batch_id', $a->id)->first();

    invViewCount($count)
        ->callTableAction('weigh', $line, ['counted_kg' => $kg, 'responsible_user_id' => $admin->id])
        ->assertHasTableActionErrors(['counted_kg']);

    expect($line->fresh()->counted_weight_kg)->toBeNull();
})->with(['negative' => '-1.000', 'four decimals' => '95.0001', 'not a number' => 'abc', 'blank' => '']);

it('accepts zero as a counted weight [BR-16]', function () {
    $admin = invScreenUser('administrador');
    [$count, $a] = invCountSession($admin);
    $line = $count->lines()->where('batch_id', $a->id)->first();

    invViewCount($count)
        ->callTableAction('weigh', $line, ['counted_kg' => '0.000', 'responsible_user_id' => $admin->id])
        ->assertHasNoTableActionErrors()
        ->assertTableColumnFormattedStateSet('difference_kg', '-100,00', $line);
});

it('accepts es-VE decimal comma when weighing a count line [BR-16][BR-01]', function () {
    $admin = invScreenUser('administrador');
    [$count, $a] = invCountSession($admin);
    $line = $count->lines()->where('batch_id', $a->id)->first();

    invViewCount($count)
        ->callTableAction('weigh', $line, ['counted_kg' => '95,250', 'responsible_user_id' => $admin->id])
        ->assertHasNoTableActionErrors()
        ->assertTableColumnFormattedStateSet('counted_weight_kg', '95,25', $line)
        ->assertTableColumnFormattedStateSet('difference_kg', '-4,75', $line);

    expect((string) $line->fresh()->counted_weight_kg)->toBe('95.250');
});

it('rejects an inactive or missing responsible when weighing [DEC-05]', function () {
    $admin = invScreenUser('administrador');
    [$count, $a] = invCountSession($admin);
    $line = $count->lines()->where('batch_id', $a->id)->first();
    $inactive = User::factory()->inactive()->create();

    invViewCount($count)
        ->callTableAction('weigh', $line, ['counted_kg' => '95.000', 'responsible_user_id' => $inactive->id])
        ->assertHasTableActionErrors(['responsible_user_id']);
    invViewCount($count)
        ->callTableAction('weigh', $line, ['counted_kg' => '95.000', 'responsible_user_id' => null])
        ->assertHasTableActionErrors(['responsible_user_id']);

    expect($line->fresh()->counted_weight_kg)->toBeNull();
});

it('confirms the count writing the adjustments and marking the session confirmed [BR-16][C15]', function () {
    $admin = invScreenUser('administrador');
    [$count, $a, $b] = invCountSession($admin);
    $butcher = User::factory()->create();
    invWeigh($count, $a->id, '95.000', $butcher->id, $admin->id);   // -5,000
    invWeigh($count, $b->id, '41.000', $admin->id, $admin->id);     // +1,000
    $auditBefore = AuditLog::count();

    invViewCount($count)
        ->assertActionVisible('confirm')
        ->callAction('confirm')
        ->assertNotified('Conteo confirmado');

    $adjustments = InventoryMovement::where('type', MovementType::CountAdjustment->value)->orderBy('batch_id')->get();

    expect($count->fresh()->status)->toBe('confirmed')
        ->and($count->fresh()->confirmed_by)->toBe($admin->id)
        ->and($adjustments)->toHaveCount(2)
        ->and((string) $adjustments[0]->quantity)->toBe('-5.000')
        ->and($adjustments[0]->responsible_user_id)->toBe($butcher->id)
        ->and($adjustments[0]->user_id)->toBe($admin->id)
        ->and((string) $adjustments[1]->quantity)->toBe('1.000')
        ->and(AuditLog::count())->toBe($auditBefore + 2)
        ->and((new StockBalance)->forBatch($a->id))->toBe('95.000')
        ->and((new StockBalance)->forBatch($b->id))->toBe('41.000');
});

it('states how many adjustments the confirmation will write [BR-16]', function () {
    $admin = invScreenUser('administrador');
    [$count, $a, $b] = invCountSession($admin);
    invWeigh($count, $a->id, '95.000', $admin->id, $admin->id);
    invWeigh($count, $b->id, '40.000', $admin->id, $admin->id);   // sin diferencia: no genera ajuste

    $component = invViewCount($count)->mountAction('confirm');
    $description = (string) $component->instance()->getMountedAction()->getModalDescription();

    expect($description)->toContain('Se escribirá 1 ajuste de inventario')->toContain('neto -5,00 kg');
});

it('shows the Action rejection when a sale lowered the balance after weighing [BR-16][DEC-07]', function () {
    $admin = invScreenUser('administrador');
    [$count, $a, $b] = invCountSession($admin);
    invWeigh($count, $a->id, '95.000', $admin->id, $admin->id);   // -5,000 guardado al pesar
    invWeigh($count, $b->id, '40.000', $admin->id, $admin->id);
    invScreenMove($a, MovementType::SaleOut, '-98.000', '-93.10', '0.9500', '2026-11-23 14:00:00');
    $before = [InventoryMovement::count(), AuditLog::count()];

    invViewCount($count)
        ->callAction('confirm')
        ->assertNotified(Notification::make()->title('No se pudo confirmar el conteo')
            ->body('El ajuste del lote L-0001 (5.000 kg) dejaría el saldo negativo: el saldo actual es 2.000 kg. Corrija el conteo con una sesión nueva.')
            ->danger());

    expect($count->fresh()->status)->toBe('draft')
        ->and([InventoryMovement::count(), AuditLog::count()])->toBe($before);
});

it('disables confirm while lines remain unweighed and enables it once all are weighed [BR-16]', function () {
    $admin = invScreenUser('administrador');
    [$count, $a, $b] = invCountSession($admin);
    invWeigh($count, $a->id, '95.000', $admin->id, $admin->id);

    invViewCount($count)
        ->assertActionVisible('confirm')
        ->assertActionDisabled('confirm');

    invWeigh($count, $b->id, '40.000', $admin->id, $admin->id);

    invViewCount($count)
        ->assertActionEnabled('confirm');
});

it('discards a draft without writing anything [BR-16][C12]', function () {
    $admin = invScreenUser('administrador');
    [$count, $a] = invCountSession($admin);
    invWeigh($count, $a->id, '95.000', $admin->id, $admin->id);
    $before = [InventoryMovement::count(), AuditLog::count()];

    invViewCount($count)
        ->callAction('cancel')
        ->assertNotified('Conteo descartado');

    expect($count->fresh()->status)->toBe('cancelled')
        ->and([InventoryMovement::count(), AuditLog::count()])->toBe($before);
});

it('makes confirmed and discarded sessions read-only [C12]', function (string $state) {
    $admin = invScreenUser('administrador');
    [$count, $a, $b] = invCountSession($admin);
    invWeigh($count, $a->id, '95.000', $admin->id, $admin->id);
    invWeigh($count, $b->id, '40.000', $admin->id, $admin->id);

    if ($state === 'confirmed') {
        app(ConfirmInventoryCountAction::class)->execute($count->id, $admin->id);
    } else {
        app(CancelInventoryCountAction::class)->execute($count->id);
    }

    $line = $count->lines()->where('batch_id', $a->id)->first();
    $before = [InventoryMovement::count(), AuditLog::count()];

    invViewCount($count)
        ->assertOk()
        ->assertActionHidden('confirm')
        ->assertActionHidden('cancel')
        ->assertTableActionHidden('weigh', $line)
        ->assertSee('L-0001');

    expect([InventoryMovement::count(), AuditLog::count()])->toBe($before);
})->with(['confirmed', 'cancelled']);

it('keeps the actions hidden for the view-only user even on a draft [C14]', function () {
    $admin = invScreenUser('administrador');
    [$count] = invCountSession($admin);
    invViewOnlyUser();

    Livewire::test(ViewInventoryCount::class, ['record' => $count->getRouteKey()])->assertForbidden();
});

it('renders the list, create and detail pages over HTTP [BR-16]', function () {
    $admin = invScreenUser('administrador');
    [$count, $a] = invCountSession($admin);
    invWeigh($count, $a->id, '95.000', $admin->id, $admin->id);

    $this->get(InventoryCountResource::getUrl('index'))->assertOk()->assertSee($count->code);
    $this->get(InventoryCountResource::getUrl('create'))->assertOk();
    $this->get(InventoryCountResource::getUrl('view', ['record' => $count]))
        ->assertOk()
        ->assertSee('1 de 2 lotes pesados')
        ->assertSeeHtml('aria-label="1 de 2 lotes pesados"')
        ->assertSee('Confirmar conteo')
        ->assertSee('Descartar');
});

it('renders a visible search label and dark mode classes in the batch picker [BR-16]', function () {
    invScreenUser('administrador');
    invScreenLot('L-0001', 'Pollo entero', ProductType::RawMaterial, '100.000', '95.00', '0.9500');

    $xpath = invScreenCreateDocument($this);
    $label = $xpath->query('//*[@data-batch-picker]//label[normalize-space()="Buscar lote por código o producto"]')->item(0);

    expect($label)->not->toBeNull();
    expect(invScreenClasses($label))->not->toContain('sr-only')
        ->toContain('dark:text-gray-200');
});
