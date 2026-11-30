@php($company = app(\App\Domain\Settings\CompanySettings::class))
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <meta name="theme-color" content="{{ $company->brandColor() }}">
        <link rel="manifest" href="/manifest.webmanifest">
        <link rel="apple-touch-icon" href="/icons/pwa-icon.svg">

        <title inertia>{{ $company->name() }}</title>
        @if ($company->faviconUrl())
            <link rel="icon" href="{{ $company->faviconUrl() }}">
        @endif

        @vite(['resources/css/app.css', 'resources/js/app.ts'])
        {{-- C6 / docs/design.md §2.4: la marca de settings sobrescribe los valores por defecto de app.css. --}}
        <style>html:root { --brand: {{ $company->brandColor() }}; --accent: {{ $company->accentColor() }}; }</style>
        @inertiaHead
    </head>
    <body class="bg-canvas font-sans text-ink antialiased">
        @inertia
    </body>
</html>
