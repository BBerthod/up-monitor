/**
 * Indice de débordement de la liste d'`Onglets`, partagé par la version Vue et la version React.
 * Pose `data-debord-debut` quand du contenu reste caché avant le bord gauche, `data-debord-fin` après le bord droit
 * (l'attribut est absent sinon) ; le CSS n'estompe que le côté concerné, sans barre visible.
 */

/** Tolérance en pixels : les positions de défilement sont fractionnaires sur les écrans à forte densité. */
const TOLERANCE = 1;

function poser(liste: HTMLElement, nom: string, present: boolean): void {
  if (liste.hasAttribute(nom) === present) return;
  if (present) liste.setAttribute(nom, '');
  else liste.removeAttribute(nom);
}

/** Recalcule les deux attributs d'après `scrollLeft`, `scrollWidth` et `clientWidth`. */
export function mesurerDebord(liste: HTMLElement): void {
  poser(liste, 'data-debord-debut', liste.scrollLeft > TOLERANCE);
  poser(liste, 'data-debord-fin', liste.scrollLeft + liste.clientWidth < liste.scrollWidth - TOLERANCE);
}

export interface SuiviDebord {
  /** À rappeler quand le contenu de la liste change sans que sa taille change (onglets ajoutés, libellés modifiés). */
  mesurer: () => void;
  /** Retire les écouteurs et l'observateur de taille. */
  arreter: () => void;
}

/** Mesure au montage, puis au défilement (écouteur passif) et au redimensionnement (`ResizeObserver` s'il existe, sinon `resize` de la fenêtre). */
export function suivreDebord(liste: HTMLElement): SuiviDebord {
  const mesurer = (): void => mesurerDebord(liste);
  liste.addEventListener('scroll', mesurer, { passive: true });
  const observateur = typeof ResizeObserver === 'function' ? new ResizeObserver(mesurer) : undefined;
  observateur?.observe(liste);
  let enfants = new Set<Element>();
  function suivreTailles(): void {
    // Une police ou un libellé peut élargir les éléments sans redimensionner la liste.
    if (observateur) {
      const suivants = new Set(liste.children);
      for (const element of enfants) if (!suivants.has(element)) observateur.unobserve(element);
      for (const element of suivants) if (!enfants.has(element)) observateur.observe(element);
      enfants = suivants;
    }
    mesurer();
  }
  if (!observateur) window.addEventListener('resize', mesurer);
  suivreTailles();
  return {
    mesurer: suivreTailles,
    arreter: () => {
      liste.removeEventListener('scroll', mesurer);
      observateur?.disconnect();
      if (!observateur) window.removeEventListener('resize', mesurer);
    },
  };
}
