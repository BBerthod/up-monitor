/** Durée du tracé d'une courbe, en ms. */
export const DUREE_TRACE_MS = 1100;
/** Retard de base d'une courbe, en ms : le retard total ajoute `distance au centre × ETALEMENT_TRACE_MS`. */
export const RETARD_TRACE_MS = 100;
/** Étalement des retards, en ms : une courbe au bord du repère démarre `ETALEMENT_TRACE_MS` plus tard qu'une courbe au centre. */
export const ETALEMENT_TRACE_MS = 900;
export const EASING_TRACE = 'cubic-bezier(.4,0,.2,1)';

/** Repère du SVG des courbes (`viewBox="0 0 1440 1000"`). */
const LARGEUR_REPERE = 1440;
const HAUTEUR_REPERE = 1000;
const DISTANCE_MAX = Math.hypot(LARGEUR_REPERE / 2, HAUTEUR_REPERE / 2);

/** Géométrie d'un tracé de `<defs>` : ce que fournit `SVGGeometryElement`. */
export interface TraceMesurable {
  getTotalLength(): number;
  getPointAtLength(distance: number): { x: number; y: number };
}
/** Animation reçue d'`element.animate` : seuls `cancel` et `onfinish` servent. */
export interface AnimationTrace {
  cancel(): void;
  onfinish: ((evenement: never) => unknown) | null;
}
/** Calque rendu par `<use>` (lueur ou trait). */
export interface CalqueAnimable {
  animate(images: Keyframe[], options: KeyframeAnimationOptions): AnimationTrace;
}
/** Une courbe : le tracé mesuré et ses deux calques, animés ensemble. */
export interface CourbeRelief {
  chemin: TraceMesurable;
  calques: CalqueAnimable[];
}
export interface PlanCourbe {
  retard: number;
  images: Keyframe[];
}

/** Échelle d'affichage du SVG : les tracés sont en `non-scaling-stroke` mais le `viewBox` est étiré, la longueur des tirets s'y corrige (marge de 8 %). */
export const echelleAffichage = (largeur: number, hauteur: number): number =>
  Math.max(largeur / LARGEUR_REPERE, hauteur / HAUTEUR_REPERE) * 1.08;

/** Retard et images clés d'une courbe, depuis sa longueur, son milieu et l'échelle d'affichage : plus la courbe est loin du centre, plus elle part tard. */
export function planifierCourbe(longueur: number, milieu: { x: number; y: number }, echelle: number): PlanCourbe {
  const distance = Math.hypot(milieu.x - LARGEUR_REPERE / 2, milieu.y - HAUTEUR_REPERE / 2) / DISTANCE_MAX;
  const tiret = `${String(Math.max(40, longueur * echelle))}px`;
  return {
    retard: RETARD_TRACE_MS + distance * ETALEMENT_TRACE_MS,
    images: [
      { strokeDasharray: `${tiret} ${tiret}`, strokeDashoffset: tiret },
      { strokeDasharray: `${tiret} ${tiret}`, strokeDashoffset: '0px' },
    ],
  };
}

/** Conditions de l'environnement qui décident si le tracé se joue. */
export interface EnvironnementTrace {
  mouvementReduit: boolean;
  ecranEtroit: boolean;
  ongletMasque: boolean;
}

/** Le tracé ne se joue que sans mouvement réduit, au-dessus de 768 px et onglet visible. */
export const doitTracer = (env: EnvironnementTrace): boolean => !env.mouvementReduit && !env.ecranEtroit && !env.ongletMasque;

/** Lit l'environnement du navigateur, au montage. */
export function lireEnvironnementTrace(): EnvironnementTrace {
  const requete = (media: string): boolean => typeof window.matchMedia === 'function' && window.matchMedia(media).matches;
  return {
    mouvementReduit: requete('(prefers-reduced-motion: reduce)'),
    ecranEtroit: requete('(max-width: 767px)'),
    ongletMasque: document.hidden,
  };
}

let dejaTrace = false;
/** Vrai une fois le tracé consommé pour ce chargement de page, qu'il ait été joué ou non. */
export const reliefDejaTrace = (): boolean => dejaTrace;
/** Remet le drapeau « déjà tracé » à zéro (tests). */
export const reinitialiserTrace = (): void => {
  dejaTrace = false;
};

/**
 * Joue le tracé : une animation par calque, retard commun aux deux calques d'une courbe, `fill: 'backwards'` (pas de `forwards`).
 * À la dernière fin, les animations sont annulées : le dessin revient à l'état de repos, sans style en ligne.
 * Renvoie la fonction qui annule tout (démontage en cours de tracé) ; elle est idempotente.
 */
export function tracerCourbes(courbes: readonly CourbeRelief[], largeur: number, hauteur: number): () => void {
  const echelle = echelleAffichage(largeur, hauteur);
  const animations: AnimationTrace[] = [];
  for (const { chemin, calques } of courbes) {
    const longueur = chemin.getTotalLength();
    // Un tracé sans longueur mesurable (rendu absent, implémentation partielle de `getTotalLength`) n'a rien à dessiner.
    if (!(longueur > 0)) continue;
    const { retard, images } = planifierCourbe(longueur, chemin.getPointAtLength(longueur / 2), echelle);
    for (const calque of calques) {
      animations.push(calque.animate(images, { duration: DUREE_TRACE_MS, delay: retard, easing: EASING_TRACE, fill: 'backwards' }));
    }
  }
  let restantes = animations.length;
  const annuler = (): void => {
    for (const animation of animations.splice(0)) {
      animation.onfinish = null;
      animation.cancel();
    }
  };
  for (const animation of animations) {
    animation.onfinish = () => {
      restantes -= 1;
      if (restantes === 0) annuler();
    };
  }
  return annuler;
}

/** Courbes du SVG des courbes : chaque `<path>` de `<defs>` avec les `<use>` qui le référencent (lueur et trait). */
export function collecterCourbes(svg: Element): CourbeRelief[] {
  const calques = [...svg.querySelectorAll('use')];
  return [...svg.querySelectorAll('defs > path')].map((chemin) => ({
    chemin: chemin as unknown as TraceMesurable,
    calques: calques.filter((u) => u.getAttribute('href') === `#${chemin.id}`) as unknown as CalqueAnimable[],
  }));
}

/**
 * Point d'entrée commun aux versions Vue et React : à appeler au montage avec le SVG des courbes, renvoie la fonction de nettoyage.
 * Le drapeau « déjà tracé » est posé au premier appel : les montages suivants (navigation interne, la coque se remonte) ne font rien.
 * Rien non plus sans `element.animate` ou `getTotalLength` (environnement de test, vieux navigateur).
 */
export function lancerTrace(svg: Element | null, env: EnvironnementTrace = lireEnvironnementTrace()): () => void {
  const aucun = (): void => undefined;
  if (dejaTrace) return aucun;
  dejaTrace = true;
  if (!svg || !doitTracer(env)) return aucun;
  const courbes = collecterCourbes(svg);
  const possible = courbes.length > 0 && courbes.every(({ chemin, calques }) =>
    typeof chemin.getTotalLength === 'function' && typeof chemin.getPointAtLength === 'function'
    && calques.length > 0 && calques.every((c) => typeof c.animate === 'function'));
  if (!possible) return aucun;
  const boite = svg.getBoundingClientRect();
  return tracerCourbes(courbes, boite.width, boite.height);
}
