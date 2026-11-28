@extends('layouts.base')

@section('content')
@php
    $authUser = auth()->user();
    // $tenantCompany y $globalMode los comparte el middleware SetTenant.
    $currentCompany = $tenantCompany ?? null;
    $activeCompanies = $authUser->activeCompanies()->get();
    $subscription = $currentCompany?->subscription;

    // Cabecera: el cargo de su ficha de Personal (o su rol en la veterinaria) y su nombre.
    $staffRecord = $currentCompany ? $authUser->personal()->with('cargo')->first() : null;
    $roleId = $currentCompany ? $authUser->companies()->where('companies.id', $currentCompany->id)->first()?->pivot?->role_id : null;
    $topbarPosition = $staffRecord?->cargo?->name
        ?? ($roleId ? \App\Models\Role::whereKey($roleId)->value('name') : null)
        ?? ($authUser->is_super_admin ? 'Superadmin' : 'Usuario');
    $topbarName = $staffRecord?->full_name ?: $authUser->name;

    // Secciones desplegables con su color; las mismas en la barra lateral y en el celular.
    $navMenu = \App\Support\Navigation::for($authUser, $currentCompany);
@endphp

{{-- Antes de pintar: si el usuario ocultó el menú lateral, que no aparezca y desaparezca. --}}
<script>try { if (localStorage.getItem('vexi.nav.collapsed') === '1') document.documentElement.classList.add('sidebar-collapsed'); } catch (e) {}</script>

<div class="app-shell d-flex">
    <aside class="app-sidebar" id="appSidebar">
        <div class="sidebar-brand">
            @include('layouts.partials.brand', ['company' => $currentCompany])
        </div>

        @include('layouts.partials.nav-menu', ['menu' => $navMenu, 'prefix' => 'side'])
    </aside>

    <main class="app-main">
        <nav class="navbar navbar-expand-lg app-topbar mb-4">
            <div class="container-fluid px-0">
                <div class="d-flex align-items-center gap-3">
                    {{-- Menú: en el celular abre el panel lateral; en la computadora oculta o muestra la barra lateral. --}}
                    <button class="btn btn-icon d-lg-none" type="button" data-bs-toggle="offcanvas" data-bs-target="#appSidebarMobile" aria-controls="appSidebarMobile" aria-label="Abrir menú">
                        <i class="bi bi-list"></i>
                    </button>
                    <button class="btn btn-icon d-none d-lg-grid" type="button" id="sidebarToggle" aria-controls="appSidebar" aria-expanded="true" aria-label="Ocultar menú" title="Ocultar menú">
                        <i class="bi bi-list"></i>
                    </button>
                    {{-- Quién está conectado: su cargo (ficha de Personal) o su rol, y su nombre. --}}
                    <div class="topbar-user">
                        <span class="topbar-position">{{ $topbarPosition }}</span>
                        <span class="topbar-name">{{ $topbarName }}</span>
                    </div>

                    {{-- El plan solo se muestra cuando hay algo que avisar (prueba, gracia o suspendido). --}}
                    @if($subscription)
                        @php
                            $badge = match (true) {
                                $subscription->isBlocked() => 'danger',
                                $subscription->inGrace() => 'warning',
                                $subscription->onTrial() => 'info',
                                $subscription->isCurrent() => null,
                                default => 'danger',
                            };
                        @endphp
                        @if($badge)
                            <span class="badge bg-{{ $badge }}" title="Plan {{ $subscription->plan?->name }}">
                                {{ $subscription->statusLabel() }}
                            </span>
                        @endif
                    @endif

                    @if($authUser->is_super_admin)
                        @php $switchable = \App\Models\Company::where('active', true)->orderBy('name')->limit(8)->get(['id', 'name']); @endphp
                        <div class="dropdown">
                            <button class="btn btn-outline-light btn-sm dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                                <i class="bi bi-buildings"></i> Cambiar veterinaria
                            </button>
                            <ul class="dropdown-menu shadow border-0">
                                @if(! ($globalMode ?? false))
                                    <li>
                                        <form action="{{ route('exit-company') }}" method="POST">
                                            @csrf
                                            <button type="submit" class="dropdown-item"><i class="bi bi-globe2"></i> Modo Global (todas)</button>
                                        </form>
                                    </li>
                                    <li><hr class="dropdown-divider"></li>
                                @endif
                                @foreach($switchable as $company)
                                    <li>
                                        <form action="{{ route('set-company', $company->id) }}" method="POST">
                                            @csrf
                                            <button type="submit" class="dropdown-item d-flex justify-content-between align-items-center gap-3">
                                                <span>{{ $company->name }}</span>
                                                @if($currentCompany && $currentCompany->id === $company->id)
                                                    <i class="bi bi-check-lg text-success"></i>
                                                @endif
                                            </button>
                                        </form>
                                    </li>
                                @endforeach
                                <li><hr class="dropdown-divider"></li>
                                <li><a class="dropdown-item" href="{{ route('companies.choose') }}"><i class="bi bi-search"></i> Ver todas…</a></li>
                            </ul>
                        </div>
                    @endif

                    @if(!auth()->user()->is_super_admin && $activeCompanies->count() > 1)
                        <div class="dropdown">
                            <button class="btn btn-outline-light btn-sm dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                                <i class="bi bi-buildings"></i> Empresa
                            </button>
                            <ul class="dropdown-menu shadow border-0">
                                @foreach($activeCompanies as $company)
                                    <li>
                                        <form action="{{ route('set-company', $company->id) }}" method="POST">
                                            @csrf
                                            <button type="submit" class="dropdown-item d-flex justify-content-between align-items-center">
                                                <span>{{ $company->name }}</span>
                                                @if($currentCompany && $currentCompany->id === $company->id)
                                                    <i class="bi bi-check-lg text-success"></i>
                                                @endif
                                            </button>
                                        </form>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                </div>

                <div class="d-flex align-items-center gap-2">
                    {{-- Ayuda: abre el manual en el tema de esta pantalla (si tiene uno). --}}
                    @php $helpAnchor = \App\Support\Manual::anchorFor($navMenu); @endphp
                    <a class="btn btn-icon" id="helpButton" href="{{ route('manual.index') }}{{ $helpAnchor ? '#'.$helpAnchor : '' }}"
                       title="{{ $helpAnchor ? 'Ayuda de esta pantalla' : 'Manual de usuario' }}" aria-label="{{ $helpAnchor ? 'Ayuda de esta pantalla' : 'Manual de usuario' }}">
                        <i class="bi bi-question-circle"></i>
                    </a>
                    @if($currentCompany)
                        @include("layouts.partials.bell")
                    @endif
                    <div class="dropdown">
                        <button class="btn btn-icon" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                            <i class="bi bi-person-circle"></i>
                        </button>
                        <ul class="dropdown-menu dropdown-menu-end shadow border-0">
                            <li><span class="dropdown-item-text text-muted">{{ auth()->user()->name }}</span></li>
                            <li><span class="dropdown-item-text text-muted small">{{ auth()->user()->email }}</span></li>
                            <li><hr class="dropdown-divider"></li>
                            <li><a class="dropdown-item" href="{{ route('profile.professional') }}"><i class="bi bi-person-badge"></i> Mi perfil profesional</a></li>
                            @if($currentCompany?->planAllows('comisiones'))
                                <li><a class="dropdown-item" href="{{ route('my-commissions') }}"><i class="bi bi-person-check"></i> Mis comisiones</a></li>
                            @endif
                        </ul>
                    </div>
                    <form action="{{ route('logout') }}" method="POST" class="m-0">
                        @csrf
                        <button class="btn btn-logout" type="submit">
                            <i class="bi bi-box-arrow-right"></i> Cerrar sesion
                        </button>
                    </form>
                </div>
            </div>
        </nav>

        @if(isset($breadcrumbs))
            <nav aria-label="breadcrumb" class="mb-4">
                <ol class="breadcrumb">
                    @foreach($breadcrumbs as $label => $url)
                        @if($loop->last)
                            <li class="breadcrumb-item active">{{ $label }}</li>
                        @else
                            <li class="breadcrumb-item"><a href="{{ $url }}" class="text-decoration-none">{{ $label }}</a></li>
                        @endif
                    @endforeach
                </ol>
            </nav>
        @endif

        @if($globalMode ?? false)
            <div class="alert alert-warning d-flex justify-content-between align-items-center" role="alert">
                <div>
                    <i class="bi bi-exclamation-triangle-fill"></i>
                    <strong>Modo Global</strong> — estás viendo datos de <strong>todas</strong> las empresas. Para agenda, consultas, ventas o inventario, entra a una veterinaria.
                </div>
                <a href="{{ route('companies.choose') }}" class="btn btn-sm btn-outline-dark">
                    Entrar a una veterinaria…
                </a>
            </div>
        @elseif($authUser->is_super_admin && $currentCompany)
            <div class="alert alert-info d-flex justify-content-between align-items-center" role="alert">
                <div>
                    <i class="bi bi-eye-fill"></i>
                    Estás viendo la plataforma como <strong>{{ $currentCompany->name }}</strong>.
                </div>
                <form action="{{ route('exit-company') }}" method="POST" class="m-0">
                    @csrf
                    <button class="btn btn-sm btn-outline-dark" type="submit">Salir del modo empresa</button>
                </form>
            </div>
        @endif

        {{-- Éxito y errores sueltos salen como aviso emergente (partials/toasts); aquí solo quedan los de formulario. --}}
        @if(collect($errors->keys())->diff(['error'])->isNotEmpty())
            <div class="alert alert-danger alert-dismissible fade show" role="alert">
                <i class="bi bi-exclamation-circle"></i>
                @if($errors->count() === 1)
                    {{ $errors->first() }}
                @else
                    <ul class="mb-0 mt-2">
                        @foreach($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                @endif
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        @endif

        @yield('page')
    </main>
</div>

<div class="offcanvas offcanvas-start" tabindex="-1" id="appSidebarMobile" aria-labelledby="appSidebarMobileLabel">
    <div class="offcanvas-header">
        <div class="offcanvas-title sidebar-brand border-0 m-0 p-0" id="appSidebarMobileLabel">@include('layouts.partials.brand', ['company' => $currentCompany])</div>
        <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Close"></button>
    </div>
    <div class="offcanvas-body p-0">
        <div class="p-3">
            @include('layouts.partials.nav-menu', ['menu' => $navMenu, 'prefix' => 'mobile'])
        </div>
    </div>
</div>

{{-- Menú: cada sección recuerda si el usuario la dejó abierta; la de la página actual se abre siempre. --}}
<script>
    (function () {
        const KEY = 'vexi.nav.open';
        const read = () => { try { return JSON.parse(localStorage.getItem(KEY)) || []; } catch (e) { return []; } };
        const write = (keys) => { try { localStorage.setItem(KEY, JSON.stringify(keys)); } catch (e) {} };

        read().forEach((key) => {
            document.querySelectorAll('.nav-section[data-nav-section="' + key + '"]').forEach((section) => {
                section.classList.add('is-open');
                section.querySelector('.collapse')?.classList.add('show');
                section.querySelector('.nav-section-toggle')?.setAttribute('aria-expanded', 'true');
            });
        });

        const remember = (event, open) => {
            const section = event.target.closest('.nav-section');
            if (!section || event.target.parentElement !== section) return;
            section.classList.toggle('is-open', open);
            const key = section.dataset.navSection;
            const keys = read().filter((k) => k !== key);
            write(open ? keys.concat(key) : keys);
        };
        document.addEventListener('show.bs.collapse', (event) => remember(event, true));
        document.addEventListener('hide.bs.collapse', (event) => remember(event, false));

        document.querySelector('.app-sidebar .app-link.active')?.scrollIntoView({ block: 'nearest' });
    })();

    // Botón ☰ en la computadora: oculta o muestra la barra lateral y lo recuerda.
    (function () {
        const KEY = 'vexi.nav.collapsed';
        const root = document.documentElement;
        const button = document.getElementById('sidebarToggle');
        if (!button) return;

        const sync = () => {
            const collapsed = root.classList.contains('sidebar-collapsed');
            const label = collapsed ? 'Mostrar menú' : 'Ocultar menú';
            button.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
            button.setAttribute('aria-label', label);
            button.title = label;
        };

        button.addEventListener('click', () => {
            const collapsed = root.classList.toggle('sidebar-collapsed');
            try { localStorage.setItem(KEY, collapsed ? '1' : '0'); } catch (e) {}
            sync();
        });
        sync();
    })();
</script>

@endsection
