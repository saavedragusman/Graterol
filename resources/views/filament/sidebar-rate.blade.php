{{-- BR-02: tasa BCV vigente en el menú lateral (d-dashboard.html). Valores y estado resueltos en servidor. --}}
<div @class([
    'erp-sidebar-rate',
    'erp-sidebar-rate--alert' => $status !== 'current',
])>
    <span class="erp-sidebar-rate__label">
        @if ($status !== 'current')
            <span class="erp-sidebar-rate__dot" aria-hidden="true"></span>
        @endif
        {{ $label }}
    </span>
    <strong class="erp-sidebar-rate__value">{{ $value }}</strong>
    @if ($detail !== null)
        <span class="erp-sidebar-rate__label">{{ $detail }}</span>
    @endif
    @if ($status !== 'current')
        <span class="erp-sidebar-rate__notice">
            {{ $status === 'missing' ? 'Falta registrar tasa' : 'Tasa desactualizada' }}
        </span>
        @if ($canManage && $manageUrl !== null)
            <a href="{{ $manageUrl }}" class="erp-sidebar-rate__action">
                Registrar tasa manual
            </a>
        @endif
    @endif
</div>
