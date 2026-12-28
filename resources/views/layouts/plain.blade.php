<!DOCTYPE html>
<html lang="en" data-accent="amber">
    <head>
        @include('layouts.head')
        <meta name="robots" content="noindex">
        <title>@yield('title') · {{ config('app.name') }}</title>
        @vite('resources/css/app.css')
    </head>
    <body class="grid min-h-dvh place-items-center bg-page p-4 font-sans text-ui-fg antialiased">
        <main class="w-full max-w-md rounded-xl border border-ui-line bg-card p-6 shadow-sm sm:p-8">
            <p class="mb-3 text-sm font-medium text-ui-fg-muted">{{ config('app.name') }}</p>
            <h1 class="text-2xl font-semibold tracking-tight">@yield('title')</h1>
            @yield('content')
        </main>
    </body>
</html>
