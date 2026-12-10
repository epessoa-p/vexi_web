@extends('layouts.app')

@section('title', 'Reglas de comisión')

@section('page')
@php
    $can = fn (string $permission) => auth()->user()->hasPermissionInCompany($permission, $tenantCompany);
    $symbol = \App\Support\Money::symbol($tenantCompany);
    $priorities = [1 => 'Persona + servicio', 2 => 'Persona + categoría', 3 => 'Equipo + servicio', 4 => 'Equipo + categoría'];
    $active = $rules->where('active', true)->count();
@endphp
<div class="container-fluid" style="max-width: 1100px;">
    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
        <div>
            <a href="{{ route('commissions.index') }}" class="btn btn-outline-secondary btn-sm mb-2"><i class="bi bi-arrow-left"></i> Comisiones</a>
            <h1 class="mb-0"><i class="bi bi-sliders"></i> Reglas de comisión</h1>
        </div>
        @if($can('commission_rules.create'))
            <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#rule-new"><i class="bi bi-plus-lg"></i> Nueva regla</button>
        @endif
    </div>

    @if($active === 0)
        <div class="alert alert-warning"><i class="bi bi-exclamation-triangle"></i> No hay ninguna regla activa: <strong>no se está generando ninguna comisión</strong>. Sin regla, no hay comisión.</div>
    @endif

    <div class="card border-0 shadow-sm mb-3">
        <div class="card-body small">
            <div class="fw-semibold mb-1"><i class="bi bi-info-circle"></i> Cómo se calcula</div>
            <ul class="mb-0 ps-3">
                <li>Al <strong>cobrar</strong> cada línea se aplica <strong>una sola regla: la más específica</strong> (1 gana a 4). Sin regla que encaje, esa línea no genera comisión.</li>
                <li>La <strong>base</strong> es el total de la línea (cantidad × precio − descuento de la línea). El descuento general de la venta lo asume la veterinaria.</li>
                <li>El <strong>monto fijo</strong> se paga una vez por línea, no por unidad.</li>
                <li>Editar o borrar una regla <strong>no cambia</strong> lo ya ganado: solo lo que se cobre de ahí en adelante.</li>
                <li>Quién atendió: lo de una consulta, internación o estudio va a su profesional; lo demás, al indicado en la venta (se puede cambiar por línea).</li>
            </ul>
        </div>
    </div>

    <div class="card border-0 shadow-sm">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead class="table-light"><tr><th class="ps-3">Prioridad</th><th>A quién</th><th>Sobre qué</th><th class="text-end">Paga</th><th>Notas</th><th class="pe-3"></th></tr></thead>
                    <tbody>
                        @forelse($rules as $rule)
                            <tr class="{{ $rule->active ? '' : 'text-muted' }}">
                                <td class="ps-3 small text-nowrap"><span class="badge bg-light text-dark border">{{ $rule->priority }}</span> {{ $priorities[$rule->priority] }}</td>
                                <td class="fw-semibold">{{ $rule->who_label }}</td>
                                <td>{{ $rule->what_label }} @unless($rule->active)<span class="badge bg-secondary ms-1">Inactiva</span>@endunless</td>
                                <td class="text-end fw-bold text-nowrap">{{ $rule->rate_label }}</td>
                                <td class="small text-muted">{{ $rule->notes }}</td>
                                <td class="pe-3 text-end text-nowrap">
                                    @if($can('commission_rules.edit'))
                                        <button class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#rule-{{ $rule->id }}" title="Editar"><i class="bi bi-pencil"></i></button>
                                    @endif
                                    @if($can('commission_rules.delete'))
                                        <form method="POST" action="{{ route('commission-rules.destroy', $rule) }}" class="d-inline" onsubmit="return confirm('¿Eliminar la regla? Las comisiones ya devengadas no cambian.')">
                                            @csrf @method('DELETE')
                                            <button class="btn btn-sm btn-outline-danger" type="submit" title="Eliminar"><i class="bi bi-trash"></i></button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="text-center text-muted py-5">Todavía no hay reglas. Empieza por una general, por ejemplo «Todo el equipo · Todos los servicios · 10 %».</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

@php
    $modals = [];
    if ($can('commission_rules.create')) $modals[] = ['id' => 'rule-new', 'rule' => null];
    if ($can('commission_rules.edit')) foreach ($rules as $rule) $modals[] = ['id' => "rule-{$rule->id}", 'rule' => $rule];
@endphp
@foreach($modals as $modal)
    @php
        $r = $modal['rule'];
        $reopen = $errors->any() && old('_modal') === $modal['id'];
        $v = fn (string $field, $default = null) => $reopen ? old($field, $default) : ($r?->{$field} ?? $default);
        $appliesTo = $v('applies_to', 'servicios');
    @endphp
    <div class="modal fade" id="{{ $modal['id'] }}" tabindex="-1" aria-hidden="true" @if($reopen) data-reopen @endif>
        <div class="modal-dialog modal-dialog-centered">
            <form class="modal-content" method="POST" action="{{ $r ? route('commission-rules.update', $r) : route('commission-rules.store') }}" data-rule-form>
                @csrf
                @if($r) @method('PUT') @endif
                <input type="hidden" name="_modal" value="{{ $modal['id'] }}">
                <div class="modal-header"><h5 class="modal-title">{{ $r ? 'Editar regla' : 'Nueva regla' }}</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body row g-3">
                    @if($reopen && $errors->any())<div class="col-12"><div class="alert alert-danger small mb-0">{{ $errors->first() }}</div></div>@endif
                    <div class="col-12">
                        <label class="form-label">A quién</label>
                        <select data-search name="user_id" class="form-select">
                            <option value="">Todo el equipo</option>
                            @foreach($professionals as $p)
                                <option value="{{ $p->id }}" @selected((string) $v('user_id') === (string) $p->id)>{{ $p->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-12">
                        <label class="form-label">Sobre qué</label>
                        <select name="applies_to" class="form-select" data-applies-to>
                            @foreach(\App\Models\CommissionRule::APPLIES_TO as $key => $label)
                                <option value="{{ $key }}" @selected($appliesTo === $key)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-12" data-service @if($appliesTo !== 'servicio') hidden @endif>
                        <label class="form-label">Servicio</label>
                        <select data-search name="service_id" class="form-select">
                            <option value="">Elige…</option>
                            @foreach($services as $service)
                                <option value="{{ $service->id }}" @selected((string) $v('service_id') === (string) $service->id)>{{ $service->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-6">
                        <label class="form-label">Tipo</label>
                        <select name="type" class="form-select">
                            @foreach(\App\Models\CommissionRule::TYPES as $key => $label)
                                <option value="{{ $key }}" @selected($v('type', 'porcentaje') === $key)>{{ $key === 'porcentaje' ? 'Porcentaje (%)' : "Monto fijo ({$symbol})" }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-6">
                        <label class="form-label">Valor</label>
                        <input type="number" name="value" step="0.01" min="0" class="form-control" value="{{ $v('value') }}" required>
                    </div>
                    <div class="col-12">
                        <label class="form-label">Notas</label>
                        <input type="text" name="notes" class="form-control" maxlength="255" value="{{ $v('notes') }}" placeholder="Por qué existe esta regla">
                    </div>
                    @if($r)
                        <div class="col-12 form-check form-switch ms-2">
                            <input class="form-check-input" type="checkbox" name="active" value="1" id="{{ $modal['id'] }}-active" @checked($reopen ? old('active') : $r->active)>
                            <label class="form-check-label" for="{{ $modal['id'] }}-active">Activa</label>
                        </div>
                    @endif
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-light border" data-bs-dismiss="modal">Cancelar</button><button class="btn btn-primary" type="submit"><i class="bi bi-check-lg"></i> Guardar</button></div>
            </form>
        </div>
    </div>
@endforeach
<script>
    document.addEventListener('change', (event) => {
        if (!event.target.matches('[data-applies-to]')) return;
        event.target.closest('[data-rule-form]')?.querySelector('[data-service]')?.toggleAttribute('hidden', event.target.value !== 'servicio');
    });
</script>
@include('admin.finance.partials.styles')
@endsection
