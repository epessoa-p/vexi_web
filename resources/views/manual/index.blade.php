@extends('layouts.app')

@section('title', 'Manual de usuario')

@php
    $topicCount = count($manual['general']) + collect($manual['sections'])->sum(fn ($s) => count($s['topics']));
@endphp

@push('styles')
<style>
    .manual-toc { position: sticky; top: 4.5rem; max-height: calc(100vh - 6rem); overflow-y: auto; }
    .manual-toc a { display: flex; align-items: center; gap: .5rem; padding: .2rem .5rem; border-radius: .4rem; color: #444; font-size: .85rem; text-decoration: none; }
    .manual-toc a:hover { background: #ececec; }
    .manual-toc .toc-section { font-size: .7rem; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; margin: .9rem 0 .25rem .5rem; }
    .manual-topic { scroll-margin-top: 5rem; border-left: 4px solid var(--sec, #94a3b8) !important; }
    .manual-topic:target { box-shadow: 0 0 0 3px color-mix(in srgb, var(--sec, #2563eb) 35%, transparent) !important; }
    .manual-topic-icon { width: 2.2rem; height: 2.2rem; border-radius: .55rem; display: grid; place-items: center; color: #fff; background: var(--sec, #64748b); flex-shrink: 0; }
    .manual-steps li { margin-bottom: .35rem; }
    .manual-section-title { color: color-mix(in srgb, var(--sec) 82%, #000); }
    @media print {
        .app-sidebar, .app-topbar, .manual-toc-col, .manual-actions, .offcanvas { display: none !important; }
        .app-main { padding: 0 !important; }
        .manual-topic { break-inside: avoid; box-shadow: none !important; }
        .manual-content { width: 100% !important; }
    }
</style>
@endpush

@section('page')
<div class="container-fluid" style="max-width: 1200px;">
    <div class="d-flex justify-content-between align-items-start mb-3 flex-wrap gap-2">
        <div>
            <h1 class="mb-1"><i class="bi bi-book"></i> Manual de usuario</h1>
            <p class="text-muted mb-0">
                Hecho a tu medida: explica solo lo que puedes usar según tu cargo{{ $company ? ' y el plan de '.$company->name : '' }}.
            </p>
        </div>
        <div class="manual-actions d-flex gap-2">
            <button type="button" class="btn btn-outline-secondary" onclick="window.print()"><i class="bi bi-printer"></i> Imprimir</button>
        </div>
    </div>

    <div class="manual-actions mb-4">
        <div class="input-group" style="max-width: 480px;">
            <span class="input-group-text bg-white"><i class="bi bi-search"></i></span>
            <input type="search" id="manualSearch" class="form-control" placeholder="Buscar en el manual: caja, vacuna, receta…" aria-label="Buscar en el manual">
        </div>
        <p id="manualEmpty" class="text-muted small mt-2 mb-0 d-none">No encontramos nada con esa palabra entre tus temas. Prueba con otra.</p>
    </div>

    <div class="row g-4">
        <aside class="col-lg-3 manual-toc-col d-none d-lg-block">
            <nav class="manual-toc" aria-label="Temas del manual">
                <div class="toc-section text-muted">General</div>
                @foreach($manual['general'] as $topic)
                    <a href="#{{ $topic['id'] }}" data-toc="{{ $topic['id'] }}"><i class="bi {{ $topic['icon'] }}"></i> {{ $topic['title'] }}</a>
                @endforeach
                @foreach($manual['sections'] as $section)
                    <div class="toc-section" style="color: {{ $section['color'] }}">{{ $section['label'] }}</div>
                    @foreach($section['topics'] as $topic)
                        <a href="#{{ $topic['id'] }}" data-toc="{{ $topic['id'] }}"><i class="bi {{ $topic['icon'] }}" style="color: {{ $section['color'] }}"></i> {{ $topic['title'] }}</a>
                    @endforeach
                @endforeach
            </nav>
        </aside>

        <div class="col-lg-9 manual-content">
            <section class="mb-4" data-manual-group>
                <h2 class="h5 fw-bold mb-3"><i class="bi bi-info-circle"></i> General</h2>
                @foreach($manual['general'] as $topic)
                    @include('manual.topic', ['topic' => $topic, 'color' => '#64748b'])
                @endforeach
            </section>

            @foreach($manual['sections'] as $section)
                <section class="mb-4" data-manual-group style="--sec: {{ $section['color'] }}">
                    <h2 class="h5 fw-bold mb-3 manual-section-title"><i class="bi {{ $section['icon'] }}"></i> {{ $section['label'] }}</h2>
                    @foreach($section['topics'] as $topic)
                        @include('manual.topic', ['topic' => $topic, 'color' => $section['color']])
                    @endforeach
                </section>
            @endforeach

            <div class="alert alert-light border small">
                <i class="bi bi-question-circle"></i>
                ¿Necesitas usar algo que no aparece aquí? El manual muestra {{ $topicCount }} {{ $topicCount === 1 ? 'tema' : 'temas' }} según tu acceso.
                Pídele al administrador de la veterinaria que revise los permisos de tu cargo.
            </div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
    (() => {
        const input = document.getElementById('manualSearch');
        const empty = document.getElementById('manualEmpty');
        const topics = [...document.querySelectorAll('[data-manual-topic]')];
        const groups = [...document.querySelectorAll('[data-manual-group]')];
        const normalize = (s) => s.toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');
        const texts = new Map(topics.map((t) => [t, normalize(t.textContent)]));

        input?.addEventListener('input', () => {
            const q = normalize(input.value.trim());
            let shown = 0;
            topics.forEach((t) => {
                const match = q === '' || texts.get(t).includes(q);
                t.classList.toggle('d-none', !match);
                document.querySelector(`[data-toc="${t.id}"]`)?.classList.toggle('d-none', !match);
                if (match) shown++;
            });
            groups.forEach((g) => g.classList.toggle('d-none', !g.querySelector('[data-manual-topic]:not(.d-none)')));
            empty.classList.toggle('d-none', shown > 0);
        });
    })();
</script>
@endpush
