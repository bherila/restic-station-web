<!DOCTYPE html>
<html lang="en" data-accent="amber">
    <head>
        @include('layouts.head')
        <title>{{ config('app.name') }}</title>
        @viteReactRefresh
        @vite(['resources/css/app.css', 'resources/js/app.tsx'])
    </head>
    <body class="bg-page font-sans text-ui-fg antialiased">
        {{-- No data goes here: the screens get it from the API (docs/openapi.yaml). --}}
        <div id="app"></div>
        <noscript><p class="p-6">This page needs JavaScript.</p></noscript>
    </body>
</html>
