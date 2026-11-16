{{--
    Marca del menú: la veterinaria activa con su logo (o el dibujo de Vexi si no
    subió uno) o, en Modo Global / sin veterinaria, el logo de Vexi.
    Parámetro: $company (?Company).
--}}
@if($company)
    <img src="{{ $company->hasOwnLogo() ? $company->logo_url : asset(\App\Models\Company::DEFAULT_MARK) }}"
         alt="{{ $company->name }}" class="brand-logo {{ $company->hasOwnLogo() ? 'brand-logo-own' : '' }}">
    <div class="min-w-0">
        <div class="brand-company text-truncate" title="{{ $company->name }}">{{ $company->name }}</div>
        <small class="brand-powered">con <img src="{{ asset('images/brand/vexi-wordmark.png') }}" alt="Vexi"></small>
    </div>
@else
    <img src="{{ asset(\App\Models\Company::DEFAULT_MARK) }}" alt="" class="brand-logo">
    <div class="min-w-0">
        <img src="{{ asset('images/brand/vexi-wordmark.png') }}" alt="Vexi" class="brand-wordmark">
        <small class="text-muted d-block">{{ ($globalMode ?? false) ? 'Modo global' : 'Plataforma' }}</small>
    </div>
@endif
