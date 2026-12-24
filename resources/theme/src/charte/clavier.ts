/**
 * Clavier et focus, sans framework : les primitives que la version Vue et la version React des composants partagent, et que les applications
 * réutilisent au lieu de les réécrire (piège de Tab, navigation aux flèches, raccourcis, retour du focus).
 * Les composables Vue (`usePiegeFocus`, `useNavigationItinerante`, `useRaccourci`) et les hooks React du même nom s'appuient dessus.
 */

const CHAMPS = 'input:not([type="hidden"]):not(:disabled), textarea:not(:disabled), select:not(:disabled), [contenteditable]:not([contenteditable="false"])';
const TABULABLES = `${CHAMPS}, button:not(:disabled), a[href], [role="menuitem"], [role="menuitemradio"], [role="menuitemcheckbox"], [tabindex]:not([tabindex="-1"])`;

/** Vrai pour un élément où l'on saisit du texte ou un choix : les flèches, Début et Fin lui appartiennent. */
export function champDeSaisie(element: Element | null): boolean {
  return element !== null && element.matches('input, textarea, select, [contenteditable]:not([contenteditable="false"])');
}

/** Premier champ de saisie actif sous `racine`, ou `null`. */
export function premierChamp(racine: ParentNode | null): HTMLElement | null {
  return racine?.querySelector<HTMLElement>(CHAMPS) ?? null;
}

/** Éléments que Tab parcourt sous `racine`, dans l'ordre du document (les entrées à `tabindex="-1"` y comprises). */
export function tabulables(racine: ParentNode): HTMLElement[] {
  return [...racine.querySelectorAll<HTMLElement>(TABULABLES)];
}

/**
 * Élément à focaliser après Tab (ou Maj+Tab si `arriere`) dans un panneau qui piège le focus : circulaire.
 * `indice` est l'élément courant (-1 : le focus est hors de la liste). `null` : aucun élément.
 */
export function piegerTab(indice: number, nombre: number, arriere: boolean): number | null {
  if (nombre <= 0) return null;
  if (indice < 0) return arriere ? nombre - 1 : 0;
  return arriere ? (indice - 1 + nombre) % nombre : (indice + 1) % nombre;
}

/**
 * Piège Tab et Maj+Tab dans `racine` : le focus circule entre ses éléments `tabulables`, sans en sortir.
 * À appeler depuis un gestionnaire `keydown`. Rend `true` (et annule l'événement) quand la touche est Tab, `false` sinon.
 */
export function pieger(
  evenement: { key: string; shiftKey: boolean; preventDefault: () => void },
  racine: ParentNode,
  filtrer?: (element: HTMLElement) => boolean,
): boolean {
  if (evenement.key !== 'Tab') return false;
  const elements = tabulables(racine);
  const liste = filtrer ? elements.filter(filtrer) : elements;
  const document = racine.ownerDocument ?? (racine as Document);
  const focus = document.activeElement;
  const indice = liste.findIndex((element) => element === focus);
  const cible = piegerTab(indice, liste.length, evenement.shiftKey);
  evenement.preventDefault();
  if (cible !== null) liste[cible]?.focus();
  return true;
}

/**
 * Mémorise l'élément qui a le focus maintenant et rend la fonction qui le lui redonne, s'il est encore dans le document.
 * Appelée plusieurs fois, la fonction ne refocalise qu'une fois.
 */
export function memoriserFocus(): () => void {
  let element: HTMLElement | null = document.activeElement instanceof HTMLElement ? document.activeElement : null;
  return () => {
    if (element?.isConnected) element.focus();
    element = null;
  };
}

export type OrientationNavigation = 'horizontale' | 'verticale' | 'grille';

export type EntreeNavigation = {
  /** `KeyboardEvent.key` : flèches, `Home`, `End`. */
  touche: string;
  /** Élément courant (-1 ou hors de la liste : le focus est hors des éléments). */
  indice: number;
  nombre: number;
  /** `horizontale` : flèches gauche et droite ; `verticale` : haut et bas ; `grille` : les quatre, `colonnes` éléments par ligne. */
  orientation: OrientationNavigation;
  /** Éléments par ligne, pour `grille` (défaut : tous sur une ligne). */
  colonnes?: number | undefined;
  /** Reprend à l'autre bout après le dernier ou le premier élément (défaut `true`). Faux : la navigation s'arrête au bord et rend `null`. */
  boucler?: boolean | undefined;
  /** Éléments à sauter : un tableau indexé comme la liste, ou une fonction de l'indice. */
  desactives?: readonly boolean[] | ((indice: number) => boolean) | undefined;
};

/**
 * Indice de l'élément à focaliser après `touche` dans une liste à tabindex itinérant, ou `null` : la touche ne navigue pas dans cette
 * orientation, ou aucun élément libre n'est atteignable. Les éléments désactivés sont sautés. Début et Fin vont au premier et au dernier élément libre.
 * Le focus hors de la liste (`indice` < 0) : une touche « suivante » va au premier élément libre, une touche « précédente » au dernier.
 */
export function navigationItinerante({ touche, indice, nombre, orientation, colonnes, boucler = true, desactives }: EntreeNavigation): number | null {
  if (nombre <= 0) return null;
  const libre = (i: number): boolean => !(typeof desactives === 'function' ? desactives(i) : desactives?.[i]);
  if (touche === 'Home') return premierIndice(nombre, libre);
  if (touche === 'End') return dernierIndice(nombre, libre);
  const largeur = orientation === 'grille' ? Math.max(1, Math.min(colonnes ?? nombre, nombre)) : 1;
  let pas: number;
  if (touche === 'ArrowRight' && orientation !== 'verticale') pas = 1;
  else if (touche === 'ArrowLeft' && orientation !== 'verticale') pas = -1;
  else if (touche === 'ArrowDown' && orientation !== 'horizontale') pas = orientation === 'grille' ? largeur : 1;
  else if (touche === 'ArrowUp' && orientation !== 'horizontale') pas = orientation === 'grille' ? -largeur : -1;
  else return null;
  const avance = pas > 0;
  if (indice < 0 || indice >= nombre) return avance ? premierIndice(nombre, libre) : dernierIndice(nombre, libre);

  const verticalGrille = orientation === 'grille' && Math.abs(pas) > 1;
  const suivant = (i: number): number | null => {
    const cible = i + pas;
    if (cible >= 0 && cible < nombre) return cible;
    if (!boucler) return null;
    if (!verticalGrille) return (cible + nombre) % nombre;
    // Haut ou bas d'une grille : même colonne, à l'autre bout.
    const colonne = i % largeur;
    return avance ? colonne : colonne + largeur * Math.floor((nombre - 1 - colonne) / largeur);
  };
  let courant = indice;
  for (let essai = 0; essai < nombre; essai++) {
    const prochain = suivant(courant);
    if (prochain === null) return null;
    if (libre(prochain)) return prochain;
    courant = prochain;
  }
  return null;
}

function premierIndice(nombre: number, libre: (i: number) => boolean): number | null {
  for (let i = 0; i < nombre; i++) if (libre(i)) return i;
  return null;
}

function dernierIndice(nombre: number, libre: (i: number) => boolean): number | null {
  for (let i = nombre - 1; i >= 0; i--) if (libre(i)) return i;
  return null;
}

/**
 * Entrée à focaliser après `touche` dans un menu : flèches haut et bas (en boucle), Début et Fin. `null` : la touche ne navigue pas.
 * `indice` est l'entrée courante (-1 : le focus est hors des entrées).
 */
export function cibleMenu(touche: string, indice: number, nombre: number): number | null {
  return navigationItinerante({ touche, indice, nombre, orientation: 'verticale' });
}

/** Les touches de l'événement qu'un motif de raccourci lit : `KeyboardEvent` en convient. */
export type ToucheClavier = { key: string; metaKey: boolean; ctrlKey: boolean; altKey: boolean; shiftKey: boolean };

export type OptionsRaccourci = {
  /** Plateforme où `mod` vaut ⌘ (vrai) ou Ctrl (faux). Absent : détectée dans `navigator`. Sert aux tests. */
  mac?: boolean | undefined;
};

/** Vrai sur macOS et iOS, où `mod` vaut ⌘ ; faux sans `navigator` (rendu serveur). */
export function plateformeMac(): boolean {
  if (typeof navigator === 'undefined') return false;
  const nav = navigator as Navigator & { userAgentData?: { platform?: string } };
  return /mac|iphone|ipad|ipod/i.test(nav.userAgentData?.platform ?? nav.platform);
}

const ALIAS_TOUCHES: Record<string, string> = {
  esc: 'escape', return: 'enter', space: ' ', espace: ' ', up: 'arrowup', down: 'arrowdown', left: 'arrowleft', right: 'arrowright', del: 'delete', plus: '+',
};

/**
 * Vrai quand `evenement` est le raccourci décrit par `motif`, en minuscules et séparé par `+` : `'mod+k'`, `'shift+?'`, `'escape'`, `'alt+arrowleft'`.
 * Modificateurs : `mod` (⌘ sur Mac, Ctrl ailleurs), `ctrl`, `meta` (`cmd`), `alt` (`option`), `shift`. Un modificateur absent du motif ne doit pas être enfoncé,
 * sauf Maj pour un symbole (`'?'` se tape avec Maj sur bien des claviers) et, avec `mod`, l'autre de Ctrl et ⌘. Alias de touches : `esc`, `space`, `up`, `down`, `left`, `right`, `del`, `plus`.
 * Un motif inconnu ne correspond à rien.
 */
export function raccourci(evenement: ToucheClavier, motif: string, { mac = plateformeMac() }: OptionsRaccourci = {}): boolean {
  const morceaux = motif.toLowerCase().split('+').map((m) => m.trim());
  const nom = morceaux.pop();
  if (!nom) return false;
  let mod = false, ctrl = false, meta = false, alt = false, shift = false;
  for (const m of morceaux) {
    if (m === 'mod') mod = true;
    else if (m === 'ctrl' || m === 'control') ctrl = true;
    else if (m === 'meta' || m === 'cmd' || m === 'command') meta = true;
    else if (m === 'alt' || m === 'option') alt = true;
    else if (m === 'shift') shift = true;
    else return false;
  }
  if (evenement.key.toLowerCase() !== (ALIAS_TOUCHES[nom] ?? nom)) return false;
  if (evenement.altKey !== alt) return false;
  // `mod` exige ⌘ (Mac) ou Ctrl (ailleurs) et tolère l'autre, sauf si le motif le nomme.
  if (!(mod && !mac && !meta) && evenement.metaKey !== (meta || (mod && mac))) return false;
  if (!(mod && mac && !ctrl) && evenement.ctrlKey !== (ctrl || (mod && !mac))) return false;
  const symbole = /^[^\p{L}\p{N}\s]$/u.test(evenement.key);
  return shift ? evenement.shiftKey : symbole || !evenement.shiftKey;
}

/**
 * Piège le focus dans `racine` : mémorise l'élément focalisé, focalise le premier champ de saisie (à défaut, le premier élément tabulable,
 * à défaut `racine` si elle porte un `tabindex`), piège Tab et Maj+Tab. Rend la fonction qui lève le piège et rend le focus à l'élément mémorisé.
 */
export function activerPiegeFocus(racine: HTMLElement): () => void {
  const rendre = memoriserFocus();
  const surTouche = (e: KeyboardEvent): void => {
    pieger(e, racine);
  };
  racine.addEventListener('keydown', surTouche);
  (premierChamp(racine) ?? tabulables(racine)[0] ?? racine).focus();
  return () => {
    racine.removeEventListener('keydown', surTouche);
    rendre();
  };
}

export type OptionsNavigationItinerante = {
  /** Sélecteur CSS des éléments de la liste, par exemple `'[role="tab"]'`. */
  selecteur: string;
  /** Défaut `horizontale`. */
  orientation?: OrientationNavigation | undefined;
  colonnes?: number | undefined;
  boucler?: boolean | undefined;
};

/**
 * Tabindex itinérant sur les éléments de `racine` qui correspondent à `selecteur` : un seul est à `tabindex="0"` (l'élément `aria-selected` ou `aria-checked`,
 * sinon celui qui l'était déjà, sinon le premier libre), les autres à `-1` ; les flèches, Début et Fin (voir `navigationItinerante`) déplacent le focus et le `tabindex="0"`.
 * Un élément désactivé (`disabled` ou `aria-disabled="true"`) est sauté. Un clic ou un focus sur un élément le rend courant.
 * `options` peut être une fonction, relue à chaque touche. Les éléments ajoutés ou retirés sont pris en compte ; `rafraichir` relit l'état (sélection, désactivation).
 * Le composant ne doit pas poser lui-même `tabindex` sur ces éléments. Rend `rafraichir` et la fonction qui retire les écouteurs.
 */
export function suivreNavigationItinerante(racine: HTMLElement, options: OptionsNavigationItinerante | (() => OptionsNavigationItinerante)): { rafraichir: () => void; arreter: () => void } {
  const lire = (): OptionsNavigationItinerante => (typeof options === 'function' ? options() : options);
  const elements = (): HTMLElement[] => [...racine.querySelectorAll<HTMLElement>(lire().selecteur)];
  const desactive = (el: HTMLElement): boolean => el.matches(':disabled') || el.getAttribute('aria-disabled') === 'true';
  const choisi = (el: HTMLElement): boolean => el.getAttribute('aria-selected') === 'true' || el.getAttribute('aria-checked') === 'true';
  const poser = (liste: HTMLElement[], courant: HTMLElement | undefined): void => {
    for (const el of liste) {
      const valeur = el === courant ? '0' : '-1';
      if (el.getAttribute('tabindex') !== valeur) el.setAttribute('tabindex', valeur);
    }
  };
  const rafraichir = (): void => {
    const liste = elements();
    const libres = liste.filter((el) => !desactive(el));
    poser(liste, libres.find(choisi) ?? libres.find((el) => el.getAttribute('tabindex') === '0') ?? libres[0]);
  };
  const surTouche = (e: KeyboardEvent): void => {
    if (e.altKey || e.ctrlKey || e.metaKey || !(e.target instanceof Element)) return;
    const liste = elements();
    const depart = e.target.closest<HTMLElement>(lire().selecteur);
    const indice = depart ? liste.indexOf(depart) : -1;
    if (indice < 0) return;
    const { orientation = 'horizontale', colonnes, boucler } = lire();
    const cible = navigationItinerante({ touche: e.key, indice, nombre: liste.length, orientation, colonnes, boucler, desactives: (i) => desactive(liste[i] as HTMLElement) });
    if (cible === null) return;
    e.preventDefault();
    const suivant = liste[cible] as HTMLElement;
    poser(liste, suivant);
    suivant.focus();
  };
  const surFocus = (e: FocusEvent): void => {
    if (!(e.target instanceof Element)) return;
    const el = e.target.closest<HTMLElement>(lire().selecteur);
    if (el && racine.contains(el) && !desactive(el)) poser(elements(), el);
  };
  racine.addEventListener('keydown', surTouche);
  racine.addEventListener('focusin', surFocus);
  const observateur = typeof MutationObserver === 'undefined' ? null : new MutationObserver(rafraichir);
  observateur?.observe(racine, { childList: true, subtree: true });
  rafraichir();
  return {
    rafraichir,
    arreter: () => {
      racine.removeEventListener('keydown', surTouche);
      racine.removeEventListener('focusin', surFocus);
      observateur?.disconnect();
    },
  };
}
