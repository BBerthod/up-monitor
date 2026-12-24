{{-- Shared shell of the error pages. Standalone on purpose: a 500 or a 503 cannot depend on the Vite build, so the
     design system stylesheets are inlined from resources/theme and the fonts are served from public/. --}}
<!DOCTYPE html>
<html lang="en" data-theme="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#0b0b0c">
    <title>@yield('code') - @yield('title') | Up</title>
    {{-- A file, not an inline script: Inertia shows an error answered to a client-side visit in an iframe, which
         inherits the policy of the open page and so refuses the nonce of this one. --}}
    <script src="/error-theme.js"></script>
    @php
        // An error page must never raise a second error: a stylesheet that cannot be read is simply skipped.
        $themeCss = static fn (string $file): string => is_readable($path = resource_path("theme/src/css/{$file}"))
            ? (string) file_get_contents($path)
            : '';
    @endphp
    <style>
        {!! str_replace('../fonts/', '/fonts/', $themeCss('police.css')) !!}
        {!! $themeCss('charte.css') !!}
        {!! $themeCss('coque.css') !!}
    </style>
    <style>
        *, *::before, *::after { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            min-height: 100vh; display: flex; align-items: center; justify-content: center;
            padding: 24px; overflow-x: clip; background: var(--fond); color: var(--texte);
            font-family: 'Inter', ui-sans-serif, system-ui, sans-serif; font-size: 14px; line-height: 1.5;
        }
        .container { position: relative; width: 100%; max-width: 440px; }
        .marque { display: flex; align-items: center; justify-content: center; gap: var(--espace-3); margin-bottom: 24px; color: var(--texte); text-decoration: none; }
        /* Same brand row as the sign-in page: the shell's .menu-nom and .menu-etiquette (coque.css, inlined above). */
        /* The reset above is unlayered, so it beats the shell's padding: give it back. */
        .marque .menu-etiquette { margin-left: 4px; padding: 1px 6px; background: var(--surface); }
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
        .titre { font-size: 20px; font-weight: 500; letter-spacing: -0.02em; margin-bottom: 8px; }
        .texte { color: var(--doux); margin-bottom: 24px; }
        .bouton {
            box-sizing: border-box; display: inline-flex; align-items: center; justify-content: center; min-height: 36px; padding: 4px 16px; cursor: pointer;
            font: 500 13px/1.4 'Inter', sans-serif; text-decoration: none;
            background: var(--accent-plein); color: var(--sur-accent-plein); border: 1px solid var(--accent-plein); border-radius: var(--rayon-plein);
            transition: background-color 0.15s ease;
        }
        .bouton:hover { background: color-mix(in srgb, var(--accent-plein) 88%, var(--texte)); }
        .bouton:focus-visible { outline: 2px solid var(--accent-trait); outline-offset: 2px; }
        /* Solid surface, same tokens as .surface-pleine in app.css, which this standalone page does not load. */
        .pied {
            width: fit-content; margin: 24px auto 0; padding: 2px 12px; text-align: center; font-size: 13px; color: var(--doux);
            background-color: var(--surface); border: 1px solid var(--bord); border-radius: var(--rayon-pastille);
        }
        @media (max-width: 639.98px) { .bouton { min-height: 44px; } }
        @media (max-width: 480px) { .carte { padding: 24px; } }
    </style>
</head>
<body>
    <main class="container">
        <a href="/" class="marque" aria-label="Up home">
            <svg xmlns="http://www.w3.org/2000/svg" width="30" height="30" viewBox="0 0 64 64" fill="none" aria-hidden="true" focusable="false" data-marque="up" data-variante="tuile"><rect x="1.25" y="1.25" width="61.5" height="61.5" rx="12.75" fill="var(--surface, #161617)" stroke="var(--bord-champ, #77716c)" stroke-width="2.5"/><path d="M11 34L16 34L23 16L30 48L35 34" stroke="var(--texte, #f2f0ed)" stroke-width="6" stroke-linecap="round" stroke-linejoin="round"/><circle cx="50" cy="34" r="6" fill="var(--accent-trait, #e3b341)"/></svg>
            <span class="menu-nom">up</span>
            <span class="menu-etiquette">Radiank</span>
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
