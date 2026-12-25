<!DOCTYPE html>
<html lang="en" data-accent="amber">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex">
        <title>@yield('title') · {{ config('app.name') }}</title>
        @vite('resources/css/app.css')
    </head>
    <body class="grid min-h-dvh place-items-center bg-stone-50 p-4 font-sans text-stone-900 antialiased">
        <main class="w-full max-w-md rounded-xl border border-stone-200 bg-white p-6 shadow-sm sm:p-8">
            <p class="mb-3 text-sm font-medium text-stone-600">{{ config('app.name') }}</p>
            <h1 class="text-2xl font-semibold tracking-tight">@yield('title')</h1>
            @yield('content')
        </main>
    </body>
</html>
