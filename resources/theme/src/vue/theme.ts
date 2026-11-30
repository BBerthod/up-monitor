import { computed, ref, type ComputedRef, type Ref } from 'vue';
import { JETONS } from '../charte/jetons';

export type ChoixTheme = 'clair' | 'sombre' | 'systeme';

export type OptionsThemeRadiank = {
  /** Clé de localStorage de la préférence (par produit : `ecryn:theme`, `up-theme`). */
  cle: string;
  /** Pose aussi la classe `dark` sur `<html>` (PrimeVue, `dark:` de Tailwind). */
  avecClasseDark?: boolean | undefined;
  /** Choix quand rien n'est stocké (`systeme` par défaut ; un produit toujours sombre passe `sombre`). */
  defaut?: ChoixTheme | undefined;
};

export type ThemeRadiank = {
  choix: Ref<ChoixTheme>;
  themeEffectif: ComputedRef<'clair' | 'sombre'>;
  estSombre: ComputedRef<boolean>;
  definir: (choix: ChoixTheme) => void;
  /** Fixe un choix explicite à l'opposé du thème affiché. */
  basculer: () => void;
};

/** Couleurs de la barre du navigateur : le fond de chaque thème. */
export const COULEUR_BARRE = { clair: JETONS.clair.fond, sombre: JETONS.sombre.fond } as const;

type Etat = ThemeRadiank & { reconfigurer: (options: OptionsThemeRadiank) => void };

const CLE_DEFAUT = 'radiank:theme';
let courant: Etat | null = null;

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

function creer(initiales: OptionsThemeRadiank): Etat {
  let options = initiales;
  const choix = ref<ChoixTheme>(lire(options.cle, options.defaut ?? 'systeme'));
  const requete = typeof window !== 'undefined' && typeof window.matchMedia === 'function' ? window.matchMedia('(prefers-color-scheme: dark)') : null;
  const systemeSombre = ref(requete?.matches ?? false);
  const themeEffectif = computed<'clair' | 'sombre'>(() => (choix.value === 'systeme' ? (systemeSombre.value ? 'sombre' : 'clair') : choix.value));
  const estSombre = computed(() => themeEffectif.value === 'sombre');

  /** `data-theme` (absent en mode système), classe `dark` si demandée, `theme-color` alignée sur le thème affiché. */
  function appliquer(): void {
    if (typeof document === 'undefined') return;
    const racine = document.documentElement;
    if (choix.value === 'systeme') racine.removeAttribute('data-theme');
    else racine.setAttribute('data-theme', choix.value === 'clair' ? 'light' : 'dark');
    if (options.avecClasseDark) racine.classList.toggle('dark', estSombre.value);
    for (const meta of document.querySelectorAll<HTMLMetaElement>('meta[name="theme-color"]')) {
      if (meta.hasAttribute('media')) meta.setAttribute('media', 'all');
      meta.setAttribute('content', COULEUR_BARRE[themeEffectif.value]);
    }
  }

  const surSysteme = (e: MediaQueryListEvent): void => {
    systemeSombre.value = e.matches;
    appliquer();
  };
  requete?.addEventListener('change', surSysteme);

  function definir(nouveau: ChoixTheme): void {
    choix.value = nouveau;
    appliquer();
    try {
      if (nouveau === 'systeme') localStorage.removeItem(options.cle);
      else localStorage.setItem(options.cle, nouveau);
    } catch {
      // Stockage indisponible (navigation privée) : le choix vaut pour la session.
    }
  }

  /** Nouvelle clé et nouvelles options sur les mêmes refs : les composants déjà montés restent branchés. */
  function reconfigurer(nouvelles: OptionsThemeRadiank): void {
    options = nouvelles;
    choix.value = lire(options.cle, options.defaut ?? 'systeme');
    appliquer();
  }

  appliquer();
  return {
    choix,
    themeEffectif,
    estSombre,
    definir,
    basculer: () => definir(estSombre.value ? 'clair' : 'sombre'),
    reconfigurer,
  };
}

/**
 * Préférence de thème partagée : clair, sombre ou système.
 * Avec des options, configure le thème (relit la préférence et l'applique tout de suite) : à appeler une fois au démarrage de l'application.
 * Sans options, rend le thème déjà configuré, c'est ce que font `BlocCompte` et `BasculeTheme` (clé `radiank:theme` si personne n'a configuré).
 */
export function useThemeRadiank(options?: OptionsThemeRadiank): ThemeRadiank {
  if (options) {
    if (courant) courant.reconfigurer(options);
    else courant = creer(options);
  } else courant ??= creer({ cle: CLE_DEFAUT });
  return courant;
}
