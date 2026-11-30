/**
 * Pilote du relief vivant, commun à la version Vue et à la version React (comme `relief-mode.ts` pour `ReliefTopo`).
 * Il choisit où dessiner (worker et `OffscreenCanvas` si le navigateur le permet, sinon le fil principal), et décide quand :
 * pause quand l'onglet est masqué, quand la fenêtre perd le focus et quand le canvas sort de l'écran ; une seule image sous `prefers-reduced-motion`.
 * Les deux chemins parlent le même protocole (`MessageRelief`) : le repli appelle directement le récepteur que le worker exécute.
 */
import { creerRecepteurRelief, DENSITE_MAX, type MessageRelief, type ToileRelief } from './relief-vivant';

/** Le strict nécessaire d'un `Worker`. */
export interface TravailleurRelief {
  postMessage(message: MessageRelief, transfert: Transferable[]): void;
  terminate(): void;
  addEventListener(type: 'error' | 'message', ecouteur: (evenement: Event) => void): void;
  removeEventListener(type: 'error' | 'message', ecouteur: (evenement: Event) => void): void;
}

type Observateur = Pick<ResizeObserver, 'observe' | 'disconnect'>;

/** Dépendances de plateforme, injectables pour les tests. Par défaut : `window`, `document`, les observateurs globaux et le worker du relief. */
export interface OptionsPiloteRelief {
  fenetre?: Pick<Window, 'addEventListener' | 'removeEventListener' | 'matchMedia' | 'getComputedStyle' | 'devicePixelRatio'>;
  document?: Pick<Document, 'hidden' | 'addEventListener' | 'removeEventListener' | 'documentElement'>;
  /** Fabrique du worker ; `null` force le dessin sur le fil principal. */
  creerTravailleur?: (() => TravailleurRelief) | null;
  ResizeObserver?: (new (rappel: (entrees: ResizeObserverEntry[]) => void) => Observateur) | undefined;
  IntersectionObserver?: (new (rappel: (entrees: IntersectionObserverEntry[]) => void) => Pick<IntersectionObserver, 'observe' | 'disconnect'>) | undefined;
  MutationObserver?: (new (rappel: () => void) => Pick<MutationObserver, 'observe' | 'disconnect'>) | undefined;
  /** Appelée quand le dessin est impossible (pas de contexte 2D, worker en erreur) : le pilote s'est déjà arrêté. */
  surEchec?: (() => void) | undefined;
}

const travailleurParDefaut = (): (() => TravailleurRelief) | null =>
  typeof Worker === 'function' ? () => new Worker(new URL('./relief-vivant.worker.ts', import.meta.url), { type: 'module' }) : null;

/**
 * Anime le relief dans `canvas` (dimensionné par la feuille de style : il remplit son conteneur) et renvoie la fonction d'arrêt,
 * qui retire minuterie, observateurs, écouteurs et worker. Couleur et opacité sont lues sur `--trait-relief` et `--relief-opacite`
 * (styles calculés du canvas), relues quand `data-theme` change sur `<html>` et quand `prefers-color-scheme` change.
 * Si la création du worker ou le transfert du canvas lève une exception, le dessin passe sans bruit sur le fil principal.
 */
export function piloterReliefVivant(canvas: HTMLCanvasElement, options: OptionsPiloteRelief = {}): () => void {
  const fenetre = options.fenetre ?? window;
  const doc = options.document ?? document;
  const creerTravailleur = 'creerTravailleur' in options ? options.creerTravailleur : travailleurParDefaut();
  const Redimension = options.ResizeObserver ?? globalThis.ResizeObserver;
  const Intersection = options.IntersectionObserver ?? globalThis.IntersectionObserver;
  const Mutation = options.MutationObserver ?? globalThis.MutationObserver;

  const densite = (): number => Math.min(DENSITE_MAX, fenetre.devicePixelRatio || 1);
  const lireStyle = (): { couleur: string; opacite: number } => {
    const style = fenetre.getComputedStyle(canvas);
    const opacite = Number.parseFloat(style.getPropertyValue('--relief-opacite'));
    return { couleur: style.getPropertyValue('--trait-relief').trim(), opacite: Number.isFinite(opacite) ? opacite : 1 };
  };
  const cadre = canvas.getBoundingClientRect();
  let largeur = cadre.width;
  let hauteur = cadre.height;
  let d = densite();
  let { couleur, opacite } = lireStyle();
  const anime = !fenetre.matchMedia('(prefers-reduced-motion: reduce)').matches;
  const sombre = fenetre.matchMedia('(prefers-color-scheme: dark)');

  let arrete = false;
  let travailleur: TravailleurRelief | undefined;
  let envoyer: (message: MessageRelief) => void = () => undefined;
  const raisons = { masque: doc.hidden, flou: false, horsEcran: false };
  let enPause = false;

  const actualiser = (): void => {
    const pause = raisons.masque || raisons.flou || raisons.horsEcran;
    if (pause === enPause) return;
    enPause = pause;
    envoyer({ type: pause ? 'pause' : 'reprendre' });
  };
  const surVisibilite = (): void => {
    raisons.masque = doc.hidden;
    actualiser();
  };
  const surFlou = (): void => {
    raisons.flou = true;
    actualiser();
  };
  const surFocus = (): void => {
    raisons.flou = false;
    actualiser();
  };
  const relireCouleur = (): void => {
    const style = lireStyle();
    if (style.couleur === couleur && style.opacite === opacite) return;
    ({ couleur, opacite } = style);
    envoyer({ type: 'couleur', couleur, opacite });
  };
  const redimension = Redimension
    ? new Redimension((entrees) => {
      const rect = entrees.at(-1)?.contentRect;
      if (!rect) return;
      const nouvelle = densite();
      if (rect.width === largeur && rect.height === hauteur && nouvelle === d) return;
      largeur = rect.width;
      hauteur = rect.height;
      d = nouvelle;
      envoyer({ type: 'redimensionner', largeur, hauteur, densite: d });
    })
    : undefined;
  const intersection = Intersection
    ? new Intersection((entrees) => {
      const entree = entrees.at(-1);
      if (!entree) return;
      raisons.horsEcran = !entree.isIntersecting;
      actualiser();
    })
    : undefined;
  const mutation = Mutation ? new Mutation(relireCouleur) : undefined;

  const arreter = (): void => {
    if (arrete) return;
    envoyer({ type: 'arreter' });
    arrete = true;
    envoyer = () => undefined;
    doc.removeEventListener('visibilitychange', surVisibilite);
    fenetre.removeEventListener('blur', surFlou);
    fenetre.removeEventListener('focus', surFocus);
    sombre.removeEventListener('change', relireCouleur);
    redimension?.disconnect();
    intersection?.disconnect();
    mutation?.disconnect();
    if (travailleur) {
      travailleur.removeEventListener('error', echouer);
      travailleur.removeEventListener('message', surMessage);
      travailleur.terminate();
      travailleur = undefined;
    }
  };
  function echouer(): void {
    if (arrete) return;
    arreter();
    options.surEchec?.();
  }
  function surMessage(evenement: Event): void {
    if ((evenement as MessageEvent<{ type?: unknown } | null>).data?.type === 'echec') echouer();
  }

  doc.addEventListener('visibilitychange', surVisibilite);
  fenetre.addEventListener('blur', surFlou);
  fenetre.addEventListener('focus', surFocus);
  sombre.addEventListener('change', relireCouleur);
  mutation?.observe(doc.documentElement, { attributes: true, attributeFilter: ['data-theme'] });
  redimension?.observe(canvas);
  intersection?.observe(canvas);

  const depart = { largeur, hauteur, densite: d, couleur, opacite, anime };
  if (creerTravailleur && typeof canvas.transferControlToOffscreen === 'function') {
    let cree: TravailleurRelief | undefined;
    try {
      cree = creerTravailleur();
      const toile: ToileRelief & Transferable = canvas.transferControlToOffscreen();
      cree.addEventListener('error', echouer);
      cree.addEventListener('message', surMessage);
      travailleur = cree;
      const actif = cree;
      envoyer = (message) => actif.postMessage(message, []);
      actif.postMessage({ type: 'demarrer', toile, ...depart }, [toile]);
    } catch {
      // Worker refusé (politique de sécurité, absence de prise en charge) ou transfert impossible : repli sur le fil principal.
      cree?.terminate();
      travailleur = undefined;
    }
  }
  if (!travailleur) {
    const recevoir = creerRecepteurRelief(echouer);
    envoyer = recevoir;
    recevoir({ type: 'demarrer', toile: canvas, ...depart });
  }
  if (!arrete && raisons.masque) actualiser();
  return arreter;
}

/** Sous cette largeur, le relief vivant laisse la place à l'image fixe de `relief.css`. */
export const REQUETE_ETROITE = '(max-width: 767px)';

/** Vrai si le navigateur donne un contexte 2D, sondé sur un canvas jetable. */
export function canvas2DDisponible(doc: Pick<Document, 'createElement'> = document): boolean {
  try {
    return doc.createElement('canvas').getContext('2d') !== null;
  } catch {
    return false;
  }
}

/**
 * Montage commun de `ReliefVivant` (Vue et React) dans sa racine `.relief-topo` : sous 768 px ou sans canvas 2D, aucun canvas,
 * `definirFixe(true)` et l'image fixe ; sinon un canvas neuf `.relief-vivant-toile`, animé par `piloterReliefVivant`.
 * Le passage de part et d'autre de 768 px monte ou retire le canvas ; un échec du dessin le retire et revient à l'image fixe.
 * Le canvas est créé ici plutôt que rendu par le composant : une fois transféré au worker, il ne peut plus servir,
 * et chaque montage (y compris le double montage du mode strict de React) en reçoit un neuf. Renvoie la fonction de démontage.
 */
export function monterReliefVivant(racine: HTMLElement, definirFixe: (fixe: boolean) => void, options: Omit<OptionsPiloteRelief, 'surEchec'> = {}): () => void {
  const doc = racine.ownerDocument;
  const etroit = (options.fenetre ?? window).matchMedia(REQUETE_ETROITE);
  let toile: HTMLCanvasElement | undefined;
  let arreterPilote: (() => void) | undefined;
  const retirer = (): void => {
    arreterPilote?.();
    arreterPilote = undefined;
    toile?.remove();
    toile = undefined;
  };
  const placer = (): void => {
    retirer();
    if (etroit.matches || !canvas2DDisponible(doc)) {
      definirFixe(true);
      return;
    }
    const nouvelle = doc.createElement('canvas');
    nouvelle.className = 'relief-vivant-toile';
    racine.append(nouvelle);
    toile = nouvelle;
    definirFixe(false);
    arreterPilote = piloterReliefVivant(nouvelle, {
      ...options,
      surEchec: () => {
        retirer();
        definirFixe(true);
      },
    });
  };
  placer();
  etroit.addEventListener('change', placer);
  return () => {
    etroit.removeEventListener('change', placer);
    retirer();
  };
}
