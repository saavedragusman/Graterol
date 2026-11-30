{{-- S8/C15: detalle de solo lectura; todo valor se escapa con {{ }}. Tokens de docs/design.md §2. --}}
<div class="space-y-4 text-sm text-ink tabular-nums dark:text-gray-100">
    <dl class="grid grid-cols-1 gap-3 sm:grid-cols-2">
        <div>
            <dt class="text-xs font-semibold uppercase tracking-wider text-ink-muted dark:text-gray-400">Fecha y hora</dt>
            <dd class="mt-0.5 font-medium text-ink dark:text-white">{{ \App\Filament\Resources\AuditLogResource::formatDateTime($log->created_at) }}</dd>
        </div>
        <div>
            <dt class="text-xs font-semibold uppercase tracking-wider text-ink-muted dark:text-gray-400">Usuario</dt>
            <dd class="mt-0.5 font-medium text-ink dark:text-white">{{ $log->user?->name ?? 'Sistema' }}</dd>
        </div>
        <div>
            <dt class="text-xs font-semibold uppercase tracking-wider text-ink-muted dark:text-gray-400">Tipo</dt>
            <dd class="mt-0.5 font-medium text-ink dark:text-white">{{ \App\Filament\Resources\AuditLogResource::typeLabel($log->auditable_type) }}</dd>
        </div>
        <div>
            <dt class="text-xs font-semibold uppercase tracking-wider text-ink-muted dark:text-gray-400">Referencia</dt>
            <dd class="mt-0.5 font-medium text-ink dark:text-white">{{ \App\Filament\Resources\AuditLogResource::reference($log) }}</dd>
        </div>
        <div>
            <dt class="text-xs font-semibold uppercase tracking-wider text-ink-muted dark:text-gray-400">Acción</dt>
            <dd class="mt-0.5 font-medium text-ink dark:text-white">{{ \App\Filament\Resources\AuditLogResource::actionLabel($log->action) }}</dd>
        </div>
        <div>
            <dt class="text-xs font-semibold uppercase tracking-wider text-ink-muted dark:text-gray-400">Motivo</dt>
            <dd class="mt-0.5 font-medium text-ink dark:text-white">{{ $log->reason ?? '—' }}</dd>
        </div>
    </dl>

    <div class="overflow-x-auto rounded-2xl border border-line-soft dark:border-white/10">
        <table class="w-full text-left">
            <thead>
                <tr class="border-b border-line-soft bg-canvas/70 text-xs font-semibold uppercase tracking-wider text-ink-muted dark:border-white/10 dark:bg-white/5 dark:text-gray-400">
                    <th class="px-3 py-2">Campo</th>
                    <th class="px-3 py-2">Antes</th>
                    <th class="px-3 py-2">Después</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-line-soft dark:divide-white/10">
                @forelse ($rows as $row)
                    <tr class="align-top">
                        <td class="px-3 py-2 font-semibold text-ink dark:text-white">{{ $row['field'] }}</td>
                        <td class="px-3 py-2 text-ink-muted dark:text-gray-300"><pre class="whitespace-pre-wrap font-sans">{{ $row['before'] }}</pre></td>
                        <td class="px-3 py-2 text-ink dark:text-gray-100"><pre class="whitespace-pre-wrap font-sans">{{ $row['after'] }}</pre></td>
                    </tr>
                @empty
                    <tr><td colspan="3" class="px-3 py-2 text-ink-muted dark:text-gray-400">Sin valores registrados.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
