{{-- Un tema del manual: qué es, cómo se usa (solo los pasos que la persona puede hacer) y consejos. --}}
<article id="{{ $topic['id'] }}" class="card border-0 shadow-sm mb-3 manual-topic" style="--sec: {{ $color }}" data-manual-topic>
    <div class="card-body">
        <div class="d-flex align-items-start gap-3 mb-2">
            <span class="manual-topic-icon"><i class="bi {{ $topic['icon'] }}"></i></span>
            <div class="flex-grow-1 min-w-0">
                <h3 class="h6 fw-bold mb-0">{{ $topic['title'] }}</h3>
                <div class="text-muted small">{{ $topic['summary'] }}</div>
            </div>
            @if($topic['url'])
                <a href="{{ $topic['url'] }}" class="btn btn-sm btn-outline-secondary text-nowrap manual-actions">Abrir <i class="bi bi-arrow-right"></i></a>
            @endif
        </div>

        @if($topic['steps'])
            <ol class="manual-steps mb-2 ps-4">
                @foreach($topic['steps'] as $step)
                    <li>{{ $step }}</li>
                @endforeach
            </ol>
        @else
            <p class="small text-muted mb-2">Con tu acceso puedes consultar esta pantalla.</p>
        @endif

        @foreach($topic['tips'] as $tip)
            <div class="small text-muted d-flex gap-2"><i class="bi bi-lightbulb text-warning"></i><span>{{ $tip }}</span></div>
        @endforeach
    </div>
</article>
