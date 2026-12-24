<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark" data-theme="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#0b0b0c">
    {{-- Apply the stored theme before first paint (no flash). Dark by default.
         The preference is `clair`, `sombre` or `systeme` (written by the design
         system's useThemeRadiank); `light` and `dark` are older values, still read.
         Keep the storage key in sync with resources/js/Composables/useTheme.ts. --}}
    <script nonce="{{ Vite::cspNonce() }}">
        (function () {
            var theme = 'dark';
            var system = false;
            // A public status page carries its own theme: 'dark', 'light', or 'auto' (the visitor's system).
            // The night view is always dark.
            var pageTheme = @json(request()->routeIs('night') ? 'dark' : (request()->routeIs('status.show') ? ($page['props']['statusPage']['theme'] ?? null) : null));
            if (pageTheme === 'light' || pageTheme === 'dark') {
                theme = pageTheme;
            } else if (pageTheme === 'auto') {
                theme = window.matchMedia && window.matchMedia('(prefers-color-scheme: light)').matches ? 'light' : 'dark';
            } else {
                try {
                    var stored = localStorage.getItem('up-theme');
                    if (stored === 'light' || stored === 'clair') theme = 'light';
                    else if (stored === 'systeme') {
                        system = true;
                        theme = window.matchMedia && window.matchMedia('(prefers-color-scheme: light)').matches ? 'light' : 'dark';
                    }
                } catch (e) {}
            }
            var root = document.documentElement;
            // "Follow the system" leaves data-theme off, like the design system hook does.
            if (system) root.removeAttribute('data-theme');
            else root.setAttribute('data-theme', theme);
            root.classList.toggle('dark', theme === 'dark');
            var meta = document.querySelector('meta[name="theme-color"]');
            if (meta) meta.setAttribute('content', theme === 'light' ? '#f4f2ef' : '#0b0b0c');
        })();
    </script>

    {{-- The `inertia` attribute lets Inertia's <Head> replace this tag on
         navigation. Without it the page emits two <title> elements and the
         browser keeps this one, so every tab reads the app name instead of
         the page title. --}}
    <title inertia>{{ config('app.name', 'Up by Radiank') }}</title>
    @if(request()->routeIs('welcome'))
    <link rel="canonical" href="{{ rtrim(config('app.url'), '/') }}/">
    @endif
    {{-- A page that ships its own `meta` prop (public status pages) gets it
         rendered here, so link previews and non-JS crawlers see it. Those tags
         carry `inertia` + head-key so the client <Head> replaces them instead
         of duplicating them. Other pages keep the global defaults. --}}
    @php
        $pageMeta = $page['props']['meta'] ?? null;
        $defaultDescription = 'Open-source uptime monitoring platform. Monitor your websites, APIs, and services with real-time alerts.';
        $metaTitle = isset($pageMeta, $page['props']['statusPage']['name']) ? $page['props']['statusPage']['name'].' status' : config('app.name', 'Up by Radiank');
        $metaDescription = $pageMeta['description'] ?? $defaultDescription;
        $metaUrl = $pageMeta['canonical'] ?? config('app.url');
    @endphp
    @if ($pageMeta)
    <meta inertia="description" name="description" content="{{ $metaDescription }}">
    <link inertia="canonical" rel="canonical" href="{{ $metaUrl }}">
    <meta inertia="og:title" property="og:title" content="{{ $metaTitle }}">
    <meta inertia="og:description" property="og:description" content="{{ $metaDescription }}">
    <meta inertia="og:type" property="og:type" content="website">
    <meta inertia="og:url" property="og:url" content="{{ $metaUrl }}">
    @else
    <meta name="description" content="{{ $metaDescription }}">

    <meta property="og:type" content="website">
    <meta property="og:title" content="{{ $metaTitle }}">
    <meta property="og:description" content="{{ $metaDescription }}">
    <meta property="og:url" content="{{ $metaUrl }}">
    @endif
    <meta property="og:image" content="{{ config('app.url') }}/icons/icon-512.png?v=3f820df6">

    <meta name="twitter:card" content="summary">
    <meta name="twitter:title" content="{{ $metaTitle }}">
    <meta name="twitter:description" content="{{ $metaDescription }}">

    <link rel="icon" type="image/svg+xml" href="/icons/icon.svg">
    <link rel="icon" type="image/png" sizes="192x192" href="/icons/icon-192.png?v=05b1dcc3">
    <link rel="apple-touch-icon" href="/icons/apple-touch-icon.png?v=da180293">
    <link rel="manifest" href="/manifest.json">

    @routes(nonce: Vite::cspNonce())
    @inertiaHead
    {{-- The page component too: without it the browser discovers its files only after running app.ts. --}}
    @vite(['resources/css/app.css', 'resources/js/app.ts', "resources/js/Pages/{$page['component']}.vue"])
</head>
<body class="antialiased">
    @inertia
</body>
</html>
