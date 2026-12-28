<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
{{-- The pages have dark colours of their own. This keeps the browser and the Dark Reader extension from adding theirs. --}}
<meta name="color-scheme" content="light dark">
<meta name="darkreader-lock">
{{-- Not built by Vite, so its address changes here when it does. --}}
<script src="{{ asset('theme.js') }}?v={{ hash_file('crc32b', public_path('theme.js')) }}"></script>
