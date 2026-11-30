import { JETONS } from '../../theme/src/charte/jetons'
import { useThemeRadiank } from '../../theme/src/vue'

export type Theme = 'dark' | 'light'

const THEME_COLOR: Record<Theme, string> = { dark: JETONS.sombre.fond, light: JETONS.clair.fond }

/**
 * The console theme preference (`clair`, `sombre` or `systeme`, stored as `up-theme`).
 * Configures the design system's shared state: call it in every layout that shows a theme
 * switch, then `BlocCompte` and `BasculeTheme` follow it. Read before first paint by the
 * inline script in app.blade.php, so keep the storage key in sync with it.
 * The Tailwind `dark:` variants follow the `dark` class, hence `avecClasseDark`.
 */
export function useUpTheme() {
    return useThemeRadiank({ cle: 'up-theme', avecClasseDark: true, defaut: 'sombre' })
}

/**
 * Put a theme on <html> without storing it: public status pages carry their own theme and
 * must never touch the console preference. Keeps `data-theme` (design system tokens), the
 * `dark` class (Tailwind `dark:`) and <meta name="theme-color"> in step.
 */
export function applyTheme(theme: Theme) {
    const root = document.documentElement
    root.dataset.theme = theme
    root.classList.toggle('dark', theme === 'dark')
    document.querySelector('meta[name="theme-color"]')?.setAttribute('content', THEME_COLOR[theme])
}
