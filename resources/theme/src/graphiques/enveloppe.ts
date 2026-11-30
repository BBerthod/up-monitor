import type { ECharts, EChartsOption } from 'echarts';
import { JETONS } from '../charte/index';
import { nomTheme } from './theme';

/** Ce que reçoit une fabrique : la largeur mesurée du conteneur (pixels) et le mode actif. */
export type ContexteGraphique = { largeur: number; sombre: boolean };
export type FabriqueGraphique = (contexte: ContexteGraphique) => EChartsOption;

/**
 * Mise à jour de l'option : `'remplacer'` (défaut) remplace l'option entière (`notMerge`) ; une liste de composants
 * fusionne la nouvelle option avec la précédente en remplaçant en entier les composants listés (`replaceMerge` d'ECharts,
 * par exemple `['series', 'xAxis']`) ; `[]` fusionne tout.
 */
export type MiseAJourGraphique = 'remplacer' | readonly string[];

/** Élément de série cliqué : part, barre, point. */
export type ElementGraphique = {
  /** Index de la série dans `option.series`. */
  serie: number;
  /** Nom de la série, chaîne vide s'il n'en a pas. */
  nomSerie: string;
  /** Index de la donnée dans la série. */
  index: number;
  /** Nom de la donnée (libellé d'une part, catégorie d'une barre), chaîne vide s'il n'en a pas. */
  nom: string;
  /** Valeur de la donnée, telle qu'ECharts la rend. */
  valeur: unknown;
};

const REQUETE_SOMBRE = '(prefers-color-scheme: dark)';

/** Mode affiché : `data-theme` de la racine s'il existe, sinon la préférence du système. */
export function modeSombre(): boolean {
  if (typeof document === 'undefined') return false;
  const choix = document.documentElement.getAttribute('data-theme');
  if (choix === 'dark') return true;
  if (choix === 'light') return false;
  return typeof window !== 'undefined' && typeof window.matchMedia === 'function' && window.matchMedia(REQUETE_SOMBRE).matches;
}

/** Appelle `rappel` quand `data-theme` ou la préférence système change. Renvoie la fonction qui retire les deux écouteurs. */
export function surChangementTheme(rappel: () => void): () => void {
  const observateur = new MutationObserver(rappel);
  observateur.observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] });
  const requete = typeof window.matchMedia === 'function' ? window.matchMedia(REQUETE_SOMBRE) : null;
  requete?.addEventListener('change', rappel);
  return () => {
    observateur.disconnect();
    requete?.removeEventListener('change', rappel);
  };
}

/** Regroupe les appels d'une même image : `planifier` en demande un, `annuler` abandonne celui en attente. */
export function regrouper(action: () => void): { planifier: () => void; annuler: () => void } {
  let id: number | null = null;
  return {
    planifier(): void {
      if (id !== null) return;
      id = requestAnimationFrame(() => {
        id = null;
        action();
      });
    },
    annuler(): void {
      if (id !== null) cancelAnimationFrame(id);
      id = null;
    },
  };
}

/** Largeur mesurée : la dernière entrée de l'observateur, sinon la largeur du conteneur. */
export function largeurMesuree(entrees: readonly ResizeObserverEntry[] | undefined, el: HTMLElement): number {
  const w = entrees?.[entrees.length - 1]?.contentRect.width;
  return w !== undefined && Number.isFinite(w) && w > 0 ? w : el.clientWidth;
}

/** Hauteur du dessin : un nombre est en pixels, une chaîne est une longueur CSS (`'50vh'`, `'100%'`…). */
export const hauteurCss = (hauteur: number | string): string => (typeof hauteur === 'number' ? `${String(hauteur)}px` : hauteur);

/** Style du conteneur du dessin : pleine largeur, hauteur demandée, défilement vertical au doigt conservé. */
export const styleDessin = (hauteur: number | string): { width: string; height: string; touchAction: string } =>
  ({ width: '100%', height: hauteurCss(hauteur), touchAction: 'pan-y' });

/** Style du texte réservé aux lecteurs d'écran. */
export const STYLE_MASQUE = {
  position: 'absolute', width: '1px', height: '1px', margin: '-1px', padding: '0', overflow: 'hidden', clip: 'rect(0 0 0 0)', whiteSpace: 'nowrap', border: '0',
} as const;

type ModuleECharts = typeof import('./modules-echarts');
let moduleECharts: Promise<ModuleECharts> | null = null;

/** Charge ECharts (import ciblé, rendu SVG, thèmes de la charte) au premier graphique affiché, hors du paquet d'entrée. */
export function chargerECharts(): Promise<ModuleECharts> {
  moduleECharts ??= import('./modules-echarts').catch((erreur: unknown) => {
    moduleECharts = null;
    throw erreur;
  });
  return moduleECharts;
}

type AxeLu = { type?: string; data?: readonly unknown[] };

/**
 * Index de la catégorie sous le point (pixels du conteneur), si le point tombe dans la grille et que le premier axe des
 * abscisses, ou à défaut des ordonnées (barres horizontales), est un axe de catégories. `null` sinon.
 */
export function categorieSousPoint(instance: ECharts, point: [number, number]): number | null {
  if (!instance.containPixel('grid', point)) return null;
  const option = instance.getOption() as { xAxis?: AxeLu[]; yAxis?: AxeLu[] };
  const x = option.xAxis?.[0];
  const y = option.yAxis?.[0];
  const [axe, coordonnee, repere] = x?.type === 'category' ? [x, 0, { xAxisIndex: 0 }] as const
    : y?.type === 'category' ? [y, 1, { yAxisIndex: 0 }] as const : [null, 0, null] as const;
  if (axe === null || repere === null) return null;
  const brut: unknown = instance.convertFromPixel(repere, point);
  const index = Math.round(Number(Array.isArray(brut) ? brut[coordonnee] : brut));
  if (!Number.isInteger(index) || index < 0 || (axe.data !== undefined && index >= axe.data.length)) return null;
  return index;
}

/** Ce que l'enveloppe lit des props à chaque usage, et ses rappels de clic. */
export type SourcesGraphique = {
  option: () => EChartsOption | undefined;
  fabrique: () => FabriqueGraphique | undefined;
  chargement: () => boolean;
  miseAJour: () => MiseAJourGraphique;
  /** Clic sur un élément de série. */
  surElement: (element: ElementGraphique) => void;
  /** Clic dans la grille d'un axe de catégories (sur une barre ou entre elles) : index de la catégorie. */
  surCategorie: (index: number) => void;
};

export type PiloteGraphique = {
  /** Reconstruit l'option et l'applique : `option` ou `fabrique` a changé (`miseAJour` est lue à chaque application). */
  afficher: () => void;
  /** Montre ou retire l'indicateur de chargement : `chargement` a changé. */
  signalerChargement: () => void;
  /** La hauteur a changé : redimensionne à l'image suivante. */
  redimensionner: () => void;
  /** Libère tout : instance, observateurs, écouteurs, chargement en cours. */
  liberer: () => void;
};

/**
 * Pilote l'instance ECharts d'un conteneur, commun aux enveloppes Vue et React. ECharts se charge à la demande et
 * l'instance n'est créée qu'une fois une largeur mesurée : la fabrique reçoit toujours une largeur réelle. L'instance suit
 * la taille du conteneur et le thème, et tout est libéré par `liberer`, y compris pendant le chargement d'ECharts.
 */
export function piloterGraphique(el: HTMLElement, sources: SourcesGraphique): PiloteGraphique {
  let instance: ECharts | null = null;
  let largeur = el.clientWidth;
  // Chaque création ou destruction change de génération : un chargement terminé après coup est abandonné.
  let generation = 0;
  let enAttente = false;
  let libere = false;

  function signalerChargement(): void {
    if (instance === null) return;
    if (sources.chargement()) instance.showLoading('default', { text: '', color: JETONS[modeSombre() ? 'sombre' : 'clair'].accentTrait, maskColor: 'transparent', lineWidth: 2 });
    else instance.hideLoading();
  }

  function afficher(): void {
    if (instance === null) return;
    const fabrique = sources.fabrique();
    const option = fabrique ? fabrique({ largeur, sombre: modeSombre() }) : sources.option();
    if (option !== undefined) {
      const miseAJour = sources.miseAJour();
      instance.setOption(option, miseAJour === 'remplacer' ? { notMerge: true } : { replaceMerge: [...miseAJour] });
    }
    signalerChargement();
  }

  function brancher(inst: ECharts): void {
    inst.on('click', (brut: unknown) => {
      const p = brut as { componentType?: string; seriesIndex?: number; seriesName?: string; dataIndex?: number; name?: string; value?: unknown };
      if (p.componentType !== 'series' || typeof p.dataIndex !== 'number') return;
      sources.surElement({ serie: p.seriesIndex ?? 0, nomSerie: p.seriesName ?? '', index: p.dataIndex, nom: p.name ?? '', valeur: p.value });
    });
    inst.getZr().on('click', (e: { offsetX: number; offsetY: number }) => {
      const index = categorieSousPoint(inst, [e.offsetX, e.offsetY]);
      if (index !== null) sources.surCategorie(index);
    });
  }

  function creer(): void {
    if (libere || instance !== null || enAttente || largeur <= 0) return;
    enAttente = true;
    const courante = generation;
    void chargerECharts().then(({ init }) => {
      if (courante !== generation) return;
      enAttente = false;
      if (largeur <= 0) return;
      instance = init(el, nomTheme(modeSombre() ? 'sombre' : 'clair'), { renderer: 'svg' });
      brancher(instance);
      afficher();
    }, (erreur: unknown) => {
      if (courante === generation) enAttente = false;
      throw erreur;
    });
  }

  function detruire(): void {
    generation++;
    enAttente = false;
    instance?.dispose();
    instance = null;
  }

  // Conteneur masqué (largeur nulle) : rien n'est redessiné, la prochaine mesure non nulle reprend.
  const ajustement = regrouper(() => {
    if (largeur <= 0) return;
    if (instance === null) {
      creer();
      return;
    }
    instance.resize();
    if (sources.fabrique()) afficher();
  });

  let observateur: ResizeObserver | null = null;
  if (typeof ResizeObserver === 'function') {
    observateur = new ResizeObserver((entrees) => {
      largeur = largeurMesuree(entrees, el);
      ajustement.planifier();
    });
    observateur.observe(el);
  }
  // Un thème ECharts ne se change pas à chaud : l'instance est recréée avec le thème du nouveau mode.
  const retirerTheme = surChangementTheme(() => {
    detruire();
    creer();
  });
  creer();

  return {
    afficher,
    signalerChargement,
    redimensionner: () => ajustement.planifier(),
    liberer(): void {
      libere = true;
      ajustement.annuler();
      observateur?.disconnect();
      observateur = null;
      retirerTheme();
      detruire();
    },
  };
}
