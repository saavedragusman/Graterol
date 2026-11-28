{{--
    M4 4.5.3 / BR-16 — selector de lotes del conteo físico como tarjetas seleccionables.
    Solo tokens de docs/design.md §2: la selección usa `brand` (no `success`, que significa
    «cubierto»); superficie `surface`, borde `line`, código en píldora `brand-soft`/`brand`.
    Las clases entran al CSS compilado por el `@source` de resources/css/filament/admin/theme.css.
--}}
@php
    $batches = $getBatches();
    $statePath = $getStatePath();
    $wireModel = $applyStateBindingModifiers('wire:model');
    $selectedIds = array_map('strval', (array) $getState());
    // Texto de búsqueda por tarjeta: código de lote y nombre del producto (sin acentos ni mayúsculas al comparar).
    $searchIndex = $batches->map(fn (array $batch): string => $batch['code'].' '.$batch['product'])->values()->all();
@endphp

<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    <div
        x-data="{
            search: '',
            texts: @js($searchIndex),
            normalize(value) {
                return (value ?? '').toString().normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().trim();
            },
            matches(index) {
                return this.normalize(this.texts[index]).includes(this.normalize(this.search));
            },
            get matchedCount() {
                return this.texts.filter((text) => this.normalize(text).includes(this.normalize(this.search))).length;
            },
            get hasSearch() {
                return this.search.trim().length > 0;
            },
            setAll(checked) {
                // Selector sin comillas dobles: el atributo x-data está delimitado por comillas dobles.
                this.$root.querySelectorAll('input[type=checkbox]').forEach((checkbox) => {
                    if (checkbox.checked === checked) {
                        return;
                    }

                    checkbox.checked = checked;
                    checkbox.dispatchEvent(new Event('change', { bubbles: true }));
                });
            },
        }"
        class="flex flex-col gap-3"
        data-batch-picker
    >
        @if ($batches->isNotEmpty())
            {{-- 1. Acciones en bloque, botones secundarios con borde de marca y 44 px (§2.5 regla 2). --}}
            <div class="flex flex-wrap gap-2">
                <button
                    type="button"
                    x-on:click="setAll(true)"
                    class="inline-flex min-h-11 items-center justify-center rounded-xl border border-brand bg-surface px-4 text-sm font-bold text-brand transition-colors hover:bg-brand-soft focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand"
                >
                    Marcar todos
                </button>
                <button
                    type="button"
                    x-on:click="setAll(false)"
                    class="inline-flex min-h-11 items-center justify-center rounded-xl border border-brand bg-surface px-4 text-sm font-bold text-brand transition-colors hover:bg-brand-soft focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand"
                >
                    Desmarcar todos
                </button>
            </div>

            {{-- 2. Búsqueda por código de lote o producto, sin distinguir mayúsculas ni acentos. --}}
            <div class="relative">
                <label for="{{ $getId() }}-search" class="sr-only">Buscar lote por código o producto</label>
                <span class="pointer-events-none absolute inset-y-0 start-0 flex items-center ps-3 text-ink-muted">
                    <x-filament::icon icon="heroicon-o-magnifying-glass" class="h-5 w-5" />
                </span>
                <input
                    id="{{ $getId() }}-search"
                    type="search"
                    x-model="search"
                    autocomplete="off"
                    placeholder="Buscar por código de lote o producto"
                    data-batch-search
                    class="min-h-11 w-full rounded-xl border border-line bg-surface py-2 ps-10 pe-12 text-base text-ink placeholder:text-ink-muted focus-visible:outline-2 focus-visible:outline-offset-0 focus-visible:outline-brand"
                />
                <button
                    type="button"
                    x-cloak
                    x-show="hasSearch"
                    x-on:click="search = ''"
                    aria-label="Limpiar la búsqueda"
                    class="absolute inset-y-0 end-0 flex w-11 items-center justify-center rounded-xl text-ink-muted hover:text-brand focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand"
                >
                    <x-filament::icon icon="heroicon-o-x-mark" class="h-5 w-5" />
                </button>
            </div>
        @endif

        {{-- 3. Nota del selector, arriba de la rejilla; conserva el texto que tenía el campo. --}}
        <p class="text-sm text-ink-muted">Por defecto, todos los lotes con saldo. Quite los que no vaya a pesar.</p>

        @if ($batches->isEmpty())
            <p class="rounded-2xl border border-line bg-surface p-4 text-sm text-ink-muted">
                No hay lotes con saldo para contar. Reciba una compra o registre un despiece antes de abrir otro conteo.
            </p>
        @else
            <div class="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-3" data-batch-grid>
                @foreach ($batches as $batch)
                    <label
                        wire:key="{{ $getId() }}-batch-{{ $batch['id'] }}"
                        x-show="matches({{ $loop->index }})"
                        class="group flex min-h-14 cursor-pointer items-center gap-3 rounded-2xl border border-line bg-surface px-3 py-2 transition-colors hover:border-brand focus-within:outline-2 focus-within:outline-offset-2 focus-within:outline-brand has-[:checked]:border-2 has-[:checked]:border-brand"
                    >
                        <input
                            type="checkbox"
                            value="{{ $batch['id'] }}"
                            @checked(in_array((string) $batch['id'], $selectedIds, true))
                            {{ $wireModel }}="{{ $statePath }}"
                            data-batch-checkbox
                            class="h-5 w-5 shrink-0 cursor-pointer accent-brand"
                        />
                        <span class="flex min-w-0 flex-1 flex-col gap-1">
                            <span class="truncate font-bold text-ink">{{ $batch['product'] }}</span>
                            <span class="w-fit rounded-full bg-canvas px-2 py-0.5 font-mono text-xs tabular-nums text-ink-muted group-has-[:checked]:bg-brand-soft group-has-[:checked]:text-brand">
                                {{ $batch['code'] }}
                            </span>
                        </span>
                        <span class="ms-auto shrink-0 text-end font-semibold tabular-nums text-ink">{{ $batch['balance'] }} kg</span>
                    </label>
                @endforeach
            </div>

            <p x-cloak x-show="hasSearch && matchedCount === 0" class="rounded-2xl border border-line bg-surface p-4 text-sm text-ink-muted">
                Ningún lote coincide con la búsqueda.
            </p>
        @endif
    </div>
</x-dynamic-component>
