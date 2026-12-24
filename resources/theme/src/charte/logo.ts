/**
 * Marques Radiank, « signe et point » : un signe au trait constant à bouts ronds et un seul point plein qui porte l'accent.
 * Repère de 64 unités, zone utile de 8 à 56 (trait et point compris), trait de 6, point de rayon 6, coordonnées sur la grille.
 * Les signes sont des données (polylignes, pavés et point) : les composants Vue et React, les favicons et la page de référence
 * passent tous par `marqueSvg`, qui en fait une chaîne SVG décorative.
 */
export type MarqueRadiank = 'radiank' | 'ecryn' | 'up' | 'tascinx';

/**
 * `tuile` : tuile de surface (jetons `--surface`, `--texte`, `--bord-champ`), sombre en thème sombre et dans les fichiers autonomes,
 * claire en thème clair, point en or des traits (`--accent-trait`). `pleine` : tuile en aplat d'or (`--accent-plein`), signe et point
 * à l'encre `--sur-accent-plein`, le point détouré d'un liseré de l'aplat qui le détache de ce qu'il touche.
 * `signe` : le signe seul, en `currentColor`, avec le point en or des traits.
 */
export type VarianteMarque = 'tuile' | 'pleine' | 'signe';

export type PointSigne = readonly [number, number];

export interface SigneMarque {
  /** Polylignes du signe, tracées au trait de `SIGNE_EPAISSEUR`, bouts et angles ronds. */
  readonly traces: readonly (readonly PointSigne[])[];
  /** Pavés pleins du signe, à coins de `SIGNE_RAYON_PAVE` : coin gauche haut, largeur, hauteur. Pour une forme pleine aux coins arrondis. */
  readonly paves?: readonly (readonly [number, number, number, number])[];
  /** Centre du point plein, de rayon `SIGNE_RAYON_POINT`. */
  readonly point: PointSigne;
  /** Liseré du point sur la tuile pleine, quand le signe demande plus que `SIGNE_LISERE_POINT` pour que le point s'en détache. */
  readonly lisere?: number;
}

export const SIGNE_VIEWBOX = '0 0 64 64';
export const SIGNE_EPAISSEUR = 6;
export const SIGNE_RAYON_POINT = 6;
export const SIGNE_RAYON_PAVE = 4;
/** Liseré d'accent qui détoure le point sur la tuile pleine. */
export const SIGNE_LISERE_POINT = 2;
/** Zone utile : tout le dessin (demi-trait et point compris) tient entre ces deux bornes, sur chaque axe. */
export const SIGNE_ZONE = { min: 8, max: 56 } as const;
/** Rayon des coins de la tuile, dans le repère de 64 (6,6 px pour une tuile de 30 px). */
export const TUILE_RAYON = 14;

/**
 * Radiank : le point rayonne ; trois rayons droits et inégaux en partent en éventail (0°, 40° et 80°, de plus en plus courts).
 * Le rayon du milieu part plus loin du point que les deux autres : leurs départs restent séparés à 16 px au lieu de faire une tache.
 * Up : un battement, une ligne qui pulse (un pic, un creux) puis file vers le point, sur sa base.
 * Ecryn : une gemme taillée (table ouverte, rondiste, pointe), le point en éclat logé contre son flanc haut droit.
 * Tascinx : un tableau de cartes portrait, trois dans la première colonne, deux dans la deuxième, colonnes plus espacées que les
 * cartes ; le point est la carte arrivée en tête de la troisième.
 */
export const SIGNES: Readonly<Record<MarqueRadiank, SigneMarque>> = {
  // Radiank descendu de 5 : sa boîte (11 à 56 en x, 16 à 47,5 en y) est centrée en hauteur ; à droite, le rayon long touche déjà la zone.
  radiank: { traces: [[[30, 22], [53, 22]], [[29.5, 32.5], [40, 41.5]], [[19.5, 35], [21, 44.5]]], point: [17, 22] },
  // Up monté de 2 : sa boîte (8 à 56 en x, 13 à 51 en y) est centrée en hauteur.
  up: { traces: [[[11, 34], [16, 34], [23, 16], [30, 48], [35, 34]]], point: [50, 34] },
  // Le point d'Ecryn est logé à une unité du losange : sur la tuile pleine, où point et signe ont la même encre, un liseré
  // de 3,5 garde entre eux un pixel au moins dès 24 px (une unité y vaut 0,375 px) ; celui de 2 les recollait.
  ecryn: { traces: [[[21, 22], [39, 22], [46, 34], [30, 50], [14, 34], [21, 22]], [[14, 34], [46, 34]]], point: [48.5, 18.5], lisere: 3.5 },
  // Cartes pleines de 9 × 13 à coins de 4 : 4 unités entre deux cartes d'une colonne, 9 entre deux colonnes.
  tascinx: {
    traces: [],
    paves: [[8, 8.5, 9, 13], [8, 25.5, 9, 13], [8, 42.5, 9, 13], [26, 8.5, 9, 13], [26, 25.5, 9, 13]],
    point: [50, 15],
  },
};

const nombre = (v: number): string => String(v);

/** Tracé SVG (`d`) d'une polyligne. */
export const cheminPolyligne = (points: readonly PointSigne[]): string => 'M' + points.map(([x, y]) => `${nombre(x)} ${nombre(y)}`).join('L');

/** Tracé SVG (`d`) d'un pavé à coins de `SIGNE_RAYON_PAVE`. */
export const cheminPave = ([x, y, l, h]: readonly [number, number, number, number]): string => {
  const r = SIGNE_RAYON_PAVE;
  const arc = (ax: number, ay: number): string => `A${nombre(r)} ${nombre(r)} 0 0 1 ${nombre(ax)} ${nombre(ay)}`;
  return (
    `M${nombre(x + r)} ${nombre(y)}H${nombre(x + l - r)}${arc(x + l, y + r)}V${nombre(y + h - r)}${arc(x + l - r, y + h)}` +
    `H${nombre(x + r)}${arc(x, y + h - r)}V${nombre(y + r)}${arc(x + r, y)}Z`
  );
};

/** Tracés au trait d'un signe : ses polylignes. */
const cheminsTrait = (signe: SigneMarque): string[] => signe.traces.map(cheminPolyligne);
/** Tous les tracés d'un signe : au trait, puis ses pavés pleins. */
const cheminsSigne = (signe: SigneMarque): string[] => [...cheminsTrait(signe), ...(signe.paves ?? []).map(cheminPave)];

/**
 * Couleur par défaut du point (tuile et signe seul) : l'or des traits, avec en repli l'or du thème sombre. Le point est un élément
 * non textuel : `--accent-trait` tient 3:1 sur `--surface` dans les deux thèmes, quand `--accent` est brun en clair et que l'aplat
 * `--accent-plein` y tombe sous 2:1.
 */
export const ACCENT_MARQUE = 'var(--accent-trait, #e3b341)';

/** Fond par défaut de la tuile pleine : l'aplat d'or, avec en repli l'or du thème sombre. Son encre est `--sur-accent-plein`. */
export const ACCENT_PLEIN_MARQUE = 'var(--accent-plein, #e3b341)';

/**
 * Couleurs des tuiles : un jeton de la charte, avec en repli sa valeur du thème sombre (un fichier SVG autonome, comme un favicon,
 * n'a pas de jetons et reste lisible sur un onglet clair comme sombre).
 */
const TUILE_FOND = 'var(--surface, #161617)';
const TUILE_BORD = 'var(--bord-champ, #77716c)';
const ENCRE_TUILE = 'var(--texte, #f2f0ed)';
const ENCRE_PLEINE = 'var(--sur-accent-plein, #1a1712)';

/** Accent accepté : couleur hexadécimale, variable CSS (avec repli hexadécimal facultatif) ou mot-clé. Évite d'injecter du balisage dans l'attribut. */
const ACCENT_VALIDE = /^(?:#[0-9a-fA-F]{3,8}|var\(--[a-z0-9-]+(?:, ?#[0-9a-fA-F]{3,8})?\)|[a-zA-Z]+)$/;

export interface OptionsMarque {
  /**
   * Couleur du point (et du fond de la tuile pleine). Par défaut, le point lit `var(--accent-trait, #e3b341)` et la tuile pleine
   * `var(--accent-plein, #e3b341)` : un accent explicite remplace l'un et l'autre.
   */
  accent?: string | undefined;
  /** Côté en pixels. Par défaut 30. */
  taille?: number | undefined;
  /** Par défaut `tuile`. */
  variante?: VarianteMarque | undefined;
}

/** SVG décoratif d'une marque : signe, point et, sauf variante `signe`, la tuile. Aucun identifiant, aucun dégradé. */
export function marqueSvg(produit: MarqueRadiank, { accent: accentDemande, taille = 30, variante = 'tuile' }: OptionsMarque = {}): string {
  const accent = accentDemande ?? (variante === 'pleine' ? ACCENT_PLEIN_MARQUE : ACCENT_MARQUE);
  if (!ACCENT_VALIDE.test(accent)) throw new Error(`Accent de marque invalide : ${accent}`);
  const signe = SIGNES[produit];
  const [cx, cy] = signe.point;
  const trait = cheminsTrait(signe).join('');
  const paves = (signe.paves ?? []).map(cheminPave).join('');
  const encre = variante === 'signe' ? 'currentColor' : variante === 'pleine' ? ENCRE_PLEINE : ENCRE_TUILE;
  const tuile =
    variante === 'tuile'
      ? `<rect x="1.25" y="1.25" width="61.5" height="61.5" rx="${nombre(TUILE_RAYON - 1.25)}" fill="${TUILE_FOND}" stroke="${TUILE_BORD}" stroke-width="2.5"/>`
      : variante === 'pleine'
        ? `<rect width="64" height="64" rx="${nombre(TUILE_RAYON)}" fill="${accent}"/>`
        : '';
  // Sur la tuile pleine, le fond porte déjà l'or : le point prend l'encre du signe, détouré d'un liseré du fond tracé
  // par-dessus le signe. Le liseré couvre l'anneau de `SIGNE_RAYON_POINT` à `SIGNE_RAYON_POINT + lisere` : le point visible garde son rayon.
  const lisere = signe.lisere ?? SIGNE_LISERE_POINT;
  const point =
    variante === 'pleine'
      ? `<circle cx="${nombre(cx)}" cy="${nombre(cy)}" r="${nombre(SIGNE_RAYON_POINT + lisere / 2)}" fill="${ENCRE_PLEINE}" stroke="${accent}" stroke-width="${nombre(lisere)}"/>`
      : `<circle cx="${nombre(cx)}" cy="${nombre(cy)}" r="${nombre(SIGNE_RAYON_POINT)}" fill="${accent}"/>`;
  return (
    `<svg xmlns="http://www.w3.org/2000/svg" width="${nombre(taille)}" height="${nombre(taille)}" viewBox="${SIGNE_VIEWBOX}" fill="none" ` +
    `aria-hidden="true" focusable="false" data-marque="${produit}" data-variante="${variante}">${tuile}` +
    (trait ? `<path d="${trait}" stroke="${encre}" stroke-width="${nombre(SIGNE_EPAISSEUR)}" stroke-linecap="round" stroke-linejoin="round"/>` : '') +
    (paves ? `<path d="${paves}" fill="${encre}"/>` : '') +
    `${point}</svg>`
  );
}

/* Noms publics antérieurs, gardés pour les applications qui synchronisent le thème : ils lisent désormais les signes ci-dessus. */

/** Pictogramme Radiank (le signe de la maison) : repère, épaisseur, tracés et point. */
export const LOGO_VIEWBOX = SIGNE_VIEWBOX;
export const LOGO_EPAISSEUR = SIGNE_EPAISSEUR;
export const LOGO_CHEMINS: readonly string[] = cheminsSigne(SIGNES.radiank);
export const LOGO_POINT = { cx: SIGNES.radiank.point[0], cy: SIGNES.radiank.point[1], r: SIGNE_RAYON_POINT } as const;

/** Couleur du point : l'or des traits, avec l'or du thème sombre en repli. */
export const LOGO_COULEUR_POINT = ACCENT_MARQUE;

/** Signe Radiank seul en chaîne (encre `currentColor`, point en accent, décoratif). */
export function logoSvg(taille = 32, couleurPoint: string = LOGO_COULEUR_POINT): string {
  return marqueSvg('radiank', { accent: couleurPoint, taille, variante: 'signe' });
}

/** Repère et épaisseur des tuiles produit : ceux des signes. */
export const MARQUE_VIEWBOX = SIGNE_VIEWBOX;
export const MARQUE_EPAISSEUR = SIGNE_EPAISSEUR;

const tracesMarque = (produit: MarqueRadiank): readonly { d: string; opacite?: number }[] => cheminsSigne(SIGNES[produit]).map((d) => ({ d }));
/** Tracés de chaque signe produit, un par polyligne ou pavé (le point est à part, dans `SIGNES`). */
export const MARQUE_ECRYN = tracesMarque('ecryn');
export const MARQUE_UP = tracesMarque('up');
export const MARQUE_TASCINX = tracesMarque('tascinx');
export const MARQUE_RADIANK = tracesMarque('radiank');

/** Tuile Ecryn pour un accent et une taille en pixels (30 sur ordinateur, 28 sur mobile). */
export function marqueEcryn(accent: string, taille = 30, variante: VarianteMarque = 'tuile'): string {
  return marqueSvg('ecryn', { accent, taille, variante });
}

/** Tuile Up pour un accent et une taille en pixels (30 sur ordinateur, 28 sur mobile). */
export function marqueUp(accent: string, taille = 30, variante: VarianteMarque = 'tuile'): string {
  return marqueSvg('up', { accent, taille, variante });
}

/** Tuile Tascinx pour un accent et une taille en pixels (30 sur ordinateur, 28 sur mobile). */
export function marqueTascinx(accent: string, taille = 30, variante: VarianteMarque = 'tuile'): string {
  return marqueSvg('tascinx', { accent, taille, variante });
}

/** Tuile Radiank pour un accent et une taille en pixels. */
export function marqueRadiank(accent: string, taille = 30, variante: VarianteMarque = 'tuile'): string {
  return marqueSvg('radiank', { accent, taille, variante });
}
