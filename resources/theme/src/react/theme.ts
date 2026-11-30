import { useCallback, useEffect, useLayoutEffect, useState } from 'react';
import { JETONS } from '../charte/jetons';

export type ChoixTheme = 'clair' | 'sombre' | 'systeme';

export type OptionsThemeRadiank = {
  /** Clé de localStorage de la préférence (par produit : `ecryn:theme`, `up-theme`). */
  cle: string;
  /** Pose aussi la classe `dark` sur `<html>` (`dark:` de Tailwind). */
  avecClasseDark?: boolean | undefined;
  /** Choix quand rien n'est stocké (`systeme` par défaut ; un produit toujours sombre passe `sombre`). */
  defaut?: ChoixTheme | undefined;
};

export type ThemeRadiank = {
  choix: ChoixTheme;
  themeEffectif: 'clair' | 'sombre';
  estSombre: boolean;
  definir: (choix: ChoixTheme) => void;
  /** Fixe un choix explicite à l'opposé du thème affiché. */
  basculer: () => void;
};

/** Couleurs de la barre du navigateur : le fond de chaque thème. */
export const COULEUR_BARRE = { clair: JETONS.clair.fond, sombre: JETONS.sombre.fond } as const;

const REQUETE_SOMBRE = '(prefers-color-scheme: dark)';

function lire(cle: string, defaut: ChoixTheme): ChoixTheme {
  try {
    const v = localStorage.getItem(cle);
    // `light` et `dark` : valeurs déjà stockées par Up sous `up-theme`.
    if (v === 'light') return 'clair';
    if (v === 'dark') return 'sombre';
    return v === 'clair' || v === 'sombre' || v === 'systeme' ? v : defaut;
  } catch {
    return defaut;
  }
}

function systemeSombre(): boolean {
  return typeof window !== 'undefined' && typeof window.matchMedia === 'function' && window.matchMedia(REQUETE_SOMBRE).matches;
}

/** `data-theme` (absent en mode système), classe `dark` si demandée, `theme-color` alignée sur le thème affiché (meta créée si absente). */
function appliquer(choix: ChoixTheme, effectif: 'clair' | 'sombre', avecClasseDark: boolean): void {
  const racine = document.documentElement;
  if (choix === 'systeme') racine.removeAttribute('data-theme');
  else racine.setAttribute('data-theme', choix === 'clair' ? 'light' : 'dark');
  if (avecClasseDark) racine.classList.toggle('dark', effectif === 'sombre');
  let metas = [...document.querySelectorAll<HTMLMetaElement>('meta[name="theme-color"]')];
  if (metas.length === 0) {
    const meta = document.createElement('meta');
    meta.name = 'theme-color';
    document.head.append(meta);
    metas = [meta];
  }
  for (const meta of metas) {
    if (meta.hasAttribute('media')) meta.setAttribute('media', 'all');
    meta.setAttribute('content', COULEUR_BARRE[effectif]);
  }
}

const useEffetSynchrone = typeof window === 'undefined' ? useEffect : useLayoutEffect;

/** Préférence de thème dans `localStorage[cle]`, `data-theme` sur <html>, meta `theme-color`, suivi de `prefers-color-scheme`. */
export function useThemeRadiank({ cle, avecClasseDark = false, defaut = 'systeme' }: OptionsThemeRadiank): ThemeRadiank {
  const [choix, setChoix] = useState<ChoixTheme>(() => lire(cle, defaut));
  const [sombreSysteme, setSombreSysteme] = useState<boolean>(systemeSombre);

  useEffect(() => {
    if (typeof window.matchMedia !== 'function') return;
    const requete = window.matchMedia(REQUETE_SOMBRE);
    const surChangement = (e: MediaQueryListEvent): void => setSombreSysteme(e.matches);
    setSombreSysteme(requete.matches);
    requete.addEventListener('change', surChangement);
    return () => requete.removeEventListener('change', surChangement);
  }, []);

  const themeEffectif: 'clair' | 'sombre' = choix === 'systeme' ? (sombreSysteme ? 'sombre' : 'clair') : choix;
  const estSombre = themeEffectif === 'sombre';
  useEffetSynchrone(() => appliquer(choix, themeEffectif, avecClasseDark), [choix, themeEffectif, avecClasseDark]);

  const definir = useCallback(
    (suivant: ChoixTheme) => {
      setChoix(suivant);
      try {
        if (suivant === 'systeme') localStorage.removeItem(cle);
        else localStorage.setItem(cle, suivant);
      } catch {
        // Stockage indisponible (navigation privée) : le choix vaut pour la session.
      }
    },
    [cle],
  );
  const basculer = useCallback(() => definir(estSombre ? 'clair' : 'sombre'), [definir, estSombre]);
  return { choix, themeEffectif, estSombre, definir, basculer };
}
