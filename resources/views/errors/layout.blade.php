{{-- Shared shell of the error pages. Standalone on purpose: a 500 or a 503 cannot depend on the Vite build, so the
     design system stylesheets are inlined from resources/theme and the fonts and relief are served from public/. --}}
<!DOCTYPE html>
<html lang="en" data-theme="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#07090a">
    <title>@yield('code') - @yield('title') | Up</title>
    <script>
        (function () {
            // Same resolution as app.blade.php: 'clair' / 'sombre' / 'systeme' (older 'light' / 'dark' still read), dark when unset.
            var theme = 'dark';
            try {
                var stored = localStorage.getItem('up-theme');
                if (stored === 'light' || stored === 'clair') theme = 'light';
                else if (stored === 'systeme' && window.matchMedia && window.matchMedia('(prefers-color-scheme: light)').matches) theme = 'light';
            } catch (e) {}
            document.documentElement.setAttribute('data-theme', theme);
            var meta = document.querySelector('meta[name="theme-color"]');
            if (meta) meta.setAttribute('content', theme === 'light' ? '#e9ece6' : '#07090a');
        })();
    </script>
    @php
        // An error page must never raise a second error: a stylesheet that cannot be read is simply skipped.
        $themeCss = static fn (string $file): string => is_readable($path = resource_path("theme/src/css/{$file}"))
            ? (string) file_get_contents($path)
            : '';
    @endphp
    <style>
        {!! str_replace('../fonts/', '/fonts/', $themeCss('police.css')) !!}
        {!! $themeCss('charte.css') !!}
        {!! $themeCss('verre.css') !!}
        {!! $themeCss('coque.css') !!}
        {!! str_replace('url("relief-', 'url("/relief-', $themeCss('relief.css')) !!}
    </style>
    <style>
        *, *::before, *::after { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            position: relative; min-height: 100vh; display: flex; align-items: center; justify-content: center;
            padding: 24px; overflow-x: clip; background: var(--fond); color: var(--texte);
            font-family: 'IBM Plex Sans', ui-sans-serif, system-ui, sans-serif; font-size: 14px; line-height: 1.5;
        }
        .decor { position: fixed; inset: 0; pointer-events: none; }
        .relief { position: absolute; inset: 0; }
        /* Isolines of the design system (relief.css, inlined above, paints them under 768px): two masks, fine then accent lines, full frame. */
        @media (min-width: 768px) {
            .relief::before, .relief::after {
                content: ''; position: absolute; inset: 0;
                -webkit-mask: center / cover no-repeat; mask: center / cover no-repeat;
            }
            .relief::before {
                background-color: var(--relief-trait-fin); opacity: var(--relief-fines-opacite);
                -webkit-mask-image: url('/relief-isolignes-fines.svg'); mask-image: url('/relief-isolignes-fines.svg');
            }
            .relief::after {
                background-color: var(--trait-relief);
                opacity: var(--relief-accent-opacite);
                -webkit-mask-image: url('/relief-isolignes-accents.svg'); mask-image: url('/relief-isolignes-accents.svg');
            }
        }
        .container { position: relative; width: 100%; max-width: 440px; }
        .marque { display: flex; align-items: center; justify-content: center; gap: 10px; margin-bottom: 24px; color: var(--texte); text-decoration: none; }
        .marque svg { border-radius: var(--rayon-logo); box-shadow: 0 4px 12px color-mix(in srgb, var(--accent-trait) 22%, transparent); }
        .nom { font-size: 17px; font-weight: 600; letter-spacing: -0.025em; }
        .etiquette-mono {
            font-family: 'IBM Plex Mono', ui-monospace, monospace; font-size: 12px; color: var(--doux);
            border: 1px solid var(--bord-verre); border-radius: var(--rayon-pastille); padding: 1px 6px;
        }
        .carte { padding: 32px; }
        .statut {
            display: flex; align-items: center; gap: 8px; margin-bottom: 16px;
            font-family: 'IBM Plex Mono', ui-monospace, monospace; font-size: 12px; font-weight: 500;
            letter-spacing: 0.08em; text-transform: uppercase; color: var(--doux);
        }
        .statut::before { content: ''; width: 8px; height: 8px; border-radius: 50%; background: var(--etat); }
        /* --etat colours the status dot; the design system's notch (.encoche, coloured by --encoche) stays for warnings and errors; a neutral page has no state to flag, and the bare notch read as a scrollbar. */
        .ton-erreur { --etat: var(--etat-erreur); }
        .ton-avert { --etat: var(--etat-avert); }
        .ton-neutre { --etat: var(--faible); }
        .ton-neutre::after { display: none; }
        .titre { font-size: 20px; font-weight: 600; margin-bottom: 8px; }
        .texte { color: var(--doux); margin-bottom: 24px; }
        .bouton {
            box-sizing: border-box; display: inline-flex; align-items: center; justify-content: center; min-height: 36px; padding: 4px 12px; cursor: pointer;
            font: 500 13px/1.4 'IBM Plex Sans', sans-serif; text-decoration: none;
            background: var(--accent-plein); color: var(--sur-accent-plein); border: 1px solid var(--accent-plein); border-radius: var(--rayon-controle);
            transition: background-color 0.15s ease;
        }
        .bouton:hover { background: color-mix(in srgb, var(--accent-plein) 88%, var(--texte)); }
        .bouton:focus-visible { outline: 2px solid var(--accent-trait); outline-offset: 2px; }
        /* Solid surface (same tokens as .surface-pleine in app.css, which this standalone page does not load): the text must not sit on the relief lines. */
        .pied {
            width: fit-content; margin: 24px auto 0; padding: 2px 12px; text-align: center; font-size: 13px; color: var(--doux);
            background-color: var(--verre-repli); border: 1px solid var(--bord-verre); border-radius: var(--rayon-pastille);
        }
        @media (max-width: 639.98px) { .bouton { min-height: 44px; } }
        @media (max-width: 480px) { .carte { padding: 24px; } }
    </style>
</head>
<body>
    <div class="decor" aria-hidden="true"><div class="halos"></div><div class="relief relief-topo"></div></div>
    <main class="container">
        <a href="/" class="marque" aria-label="Up home">
            <svg xmlns="http://www.w3.org/2000/svg" width="30" height="30" viewBox="0 0 64 64" fill="none" aria-hidden="true" focusable="false" data-marque="up" data-variante="tuile"><rect x="1.25" y="1.25" width="61.5" height="61.5" rx="12.75" fill="var(--verre-repli)" stroke="var(--faible)" stroke-width="2.5"/><path d="M11 36L16 36L23 18L30 50L35 36" stroke="var(--texte)" stroke-width="6" stroke-linecap="round" stroke-linejoin="round"/><circle cx="50" cy="36" r="6" fill="var(--accent-trait)"/></svg>
            <span class="nom">up</span>
            <span class="etiquette-mono">Radiank</span>
        </a>
        <div class="carte encoche encoche-@yield('tone', 'neutre') ton-@yield('tone', 'neutre')">
            <p class="statut">@yield('code') &middot; @yield('label')</p>
            <h1 class="titre">@yield('title')</h1>
            <p class="texte">@yield('message')</p>
            @yield('action')
        </div>
        <p class="pied">Powered by Up</p>
    </main>
</body>
</html>
