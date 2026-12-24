// Theme of the error pages (resources/views/errors/layout.blade.php), set before first paint. Same resolution as
// app.blade.php: 'clair' / 'sombre' / 'systeme' (older 'light' / 'dark' still read), dark when unset.
(function () {
    var theme = 'dark';
    try {
        var stored = localStorage.getItem('up-theme');
        if (stored === 'light' || stored === 'clair') theme = 'light';
        else if (stored === 'systeme' && window.matchMedia && window.matchMedia('(prefers-color-scheme: light)').matches) theme = 'light';
    } catch (e) {}
    document.documentElement.setAttribute('data-theme', theme);
    var meta = document.querySelector('meta[name="theme-color"]');
    if (meta) meta.setAttribute('content', theme === 'light' ? '#f4f2ef' : '#0b0b0c');
})();
