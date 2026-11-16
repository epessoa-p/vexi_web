<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Vexi')</title>
    <link rel="icon" href="{{ asset('favicon.ico') }}" sizes="any">
    <link rel="icon" type="image/png" href="{{ asset('images/brand/favicon-64.png') }}">
    @include('layouts.partials.assets')
    @stack('styles')
</head>
<body>
    @yield('content')

    @include('layouts.partials.toasts')

    @stack('scripts')
</body>
</html>
