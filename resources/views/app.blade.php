<!DOCTYPE html>
<html lang="en" data-accent="amber">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>{{ config('app.name') }}</title>
        @viteReactRefresh
        @vite(['resources/css/app.css', 'resources/js/app.tsx'])
    </head>
    <body class="bg-stone-50 font-sans text-stone-900 antialiased">
        {{-- No data goes here: the screens get it from the API (docs/openapi.yaml). --}}
        <div id="app"></div>
        <noscript><p class="p-6">This page needs JavaScript.</p></noscript>
    </body>
</html>
