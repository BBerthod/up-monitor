/**
 * Isolignes du relief des écrans de travail (`ReliefTopo`) : une carte topographique plein cadre, au repère 1440 × 1000.
 * Le champ de hauteur est un bruit lisse basse fréquence dont le domaine est déformé par un second bruit (domain warping), posé sur
 * une pente : de longues bandes de lignes presque parallèles serpentent d'un bord à l'autre, et quelques foyers irréguliers se ferment
 * là où le bruit l'emporte sur la pente. Le champ est flouté, sa pente égalisée (écartement presque constant des courbes), puis
 * flouté encore. Les niveaux, équidistants puis écartés des cols, sont extraits par le marching squares de `relief.ts`, chaînés,
 * rééchantillonnés à pas constant, lissés, arrondis sous un rayon minimal, puis tracés en Catmull-Rom. Un niveau sur
 * `PAS_ACCENT_ISOLIGNES` est accentué.
 * Tout dépend d'une graine fixe : même graine, mêmes tracés.
 * Décor uniquement. Le relief vivant des pages hors application (`relief-vivant.ts`, `relief-fixe.svg`) n'utilise pas ce module.
 */
import { segmentsNiveau } from './relief';

/** Repère des tracés (`viewBox="0 0 1440 1000"`). */
export const LARGEUR_ISOLIGNES = 1440;
export const HAUTEUR_ISOLIGNES = 1000;
/** Graine du générateur : elle fixe les bruits et donc tout le dessin. */
export const GRAINE_ISOLIGNES = 25;
/** Nombre de niveaux du champ. */
export const NIVEAUX_ISOLIGNES = 27;
/** Un niveau sur `PAS_ACCENT_ISOLIGNES` est accentué. */
export const PAS_ACCENT_ISOLIGNES = 9;
/** Épaisseurs du trait en pixels CSS (`non-scaling-stroke`) : ligne fine, et ligne accentuée d'un demi-pixel plus épaisse ; l'accent se lit d'abord à sa couleur, l'or. */
export const EPAISSEUR_FINE = 2.5;
export const EPAISSEUR_ACCENT = 3;

export interface OptionsIsolignes {
  graine?: number | undefined;
  niveaux?: number | undefined;
}

type Point = [number, number];

/** Une courbe rééchantillonnée : sommets en unités du repère ; une boucle ne répète pas son premier sommet. */
export interface CourbeIsoligne {
  points: Point[];
  fermee: boolean;
}
export interface NiveauIsolignes {
  /** Rang du niveau, du plus bas au plus haut. */
  rang: number;
  accent: boolean;
  courbes: CourbeIsoligne[];
}
export interface Isolignes {
  niveaux: NiveauIsolignes[];
  /** Phase retenue : les niveaux `rang % PAS_ACCENT_ISOLIGNES === phase` sont accentués. */
  phase: number;
}

/** Générateur pseudo-aléatoire mulberry32 : déterministe pour une graine donnée. */
function aleatoire(graine: number): () => number {
  let a = graine >>> 0;
  return () => {
    a = (a + 0x6d2b79f5) >>> 0;
    let t = a;
    t = Math.imul(t ^ (t >>> 15), t | 1);
    t ^= t + Math.imul(t ^ (t >>> 7), t | 61);
    return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
  };
}

const W = LARGEUR_ISOLIGNES;
const H = HAUTEUR_ISOLIGNES;
/** Pas de la grille d'échantillonnage du champ, en unités du repère. */
const MAILLE = 4;
/** Pas du rééchantillonnage des courbes avant lissage. */
const PAS_SOMMETS = 12;
/** Distance minimale d'un niveau à la valeur d'un col, en part de l'écart entre niveaux : une ligne qui passe par un col y fait une pointe. */
const ECART_COL = 0.2;
/** Flou du champ avant égalisation, puis après, en mailles : il efface le tremblé que la grille donnerait aux courbes. */
const FLOU_CHAMP = 2;
const FLOU_FINAL = 2;
/** Égalisation de la pente : itérations et facteur de sur-relaxation. */
const ITERATIONS_PENTE = 300;
const RELAXATION = 1.9;
/** Passes de lissage binomial des courbes rééchantillonnées. */
const PASSES_LISSAGE = 2;
/**
 * Rayon de courbure minimal d'une courbe, en unités du repère (environ 20 px à 1440 × 900) ; tours de rééchantillonnage et passes
 * par tour, au plus, pour l'atteindre.
 */
const RAYON_MIN = 18;
const TOURS_COURBURE = 12;
const PASSES_COURBURE = 30;

/**
 * Recette du champ, en cycles par largeur de cadre : fréquence du bruit de hauteur et nombre d'octaves, fréquence et force de la
 * déformation du domaine, pente (en unités de bruit par largeur) et son angle, écrêtage du bruit. Valeurs retenues par balayage avec
 * la graine : 11 foyers de 1 à 2 anneaux, près de 80 % de lignes ouvertes, 29 à 43 lignes par coupe horizontale. Le dessin y est sensible :
 * changer une décimale change le dessin, à remesurer (`tests/relief-isolignes.test.ts`).
 */
const RECETTE = { frequence: 2.93, octaves: 2, frequenceDeformation: 0.977, deformation: 0.857, pente: 1.093, anglePente: 0.431, ecretage: 0.621 };

/** Bruit de gradient (Perlin) à table de permutation tirée de la graine ; valeurs dans [-1, 1] environ. */
function bruitGradient(hasard: () => number): (x: number, y: number) => number {
  const ordre = Array.from({ length: 256 }, (_, i) => i);
  for (let i = 255; i > 0; i--) {
    const j = Math.floor(hasard() * (i + 1));
    [ordre[i], ordre[j]] = [ordre[j]!, ordre[i]!];
  }
  const perm = new Uint8Array(512);
  for (let i = 0; i < 512; i++) perm[i] = ordre[i & 255]!;
  const gx = new Float64Array(256);
  const gy = new Float64Array(256);
  for (let i = 0; i < 256; i++) {
    const angle = 2 * Math.PI * hasard();
    gx[i] = Math.cos(angle);
    gy[i] = Math.sin(angle);
  }
  const lisse = (t: number): number => t * t * t * (t * (t * 6 - 15) + 10);
  return (x, y) => {
    const xi = Math.floor(x);
    const yi = Math.floor(y);
    const fx = x - xi;
    const fy = y - yi;
    const X = xi & 255;
    const Y = yi & 255;
    const coin = (i: number, j: number): number => {
      const h = perm[perm[X + i]! + Y + j]!;
      return gx[h]! * (fx - i) + gy[h]! * (fy - j);
    };
    const u = lisse(fx);
    const v = lisse(fy);
    const bas = coin(0, 0) + (coin(1, 0) - coin(0, 0)) * u;
    const haut = coin(0, 1) + (coin(1, 1) - coin(0, 1)) * u;
    return 1.4 * (bas + (haut - bas) * v);
  };
}

/** Somme d'octaves d'un bruit, chaque octave deux fois plus fine et deux fois plus faible ; normalisée. */
function octaves(bruit: (x: number, y: number) => number, x: number, y: number, nombre: number): number {
  let somme = 0;
  let poids = 1;
  let total = 0;
  for (let o = 0, f = 1; o < nombre; o++, f *= 2) {
    somme += poids * bruit(x * f + 17.3 * o, y * f - 9.1 * o);
    total += poids;
    poids /= 2;
  }
  return somme / total;
}

/** Champ de hauteur : bruit de hauteur lu en un point déplacé par deux autres bruits, plus la pente. */
function creerChamp(graine: number): (x: number, y: number) => number {
  const hasard = aleatoire(graine);
  const hauteur = bruitGradient(hasard);
  const decalageX = bruitGradient(hasard);
  const decalageY = bruitGradient(hasard);
  const { frequence, frequenceDeformation, deformation, pente, anglePente, ecretage } = RECETTE;
  const px = (pente * Math.cos(anglePente)) / W;
  const py = (pente * Math.sin(anglePente)) / W;
  return (x, y) => {
    const u = (x / W) * frequence;
    const v = (y / W) * frequence;
    const du = octaves(decalageX, u * frequenceDeformation, v * frequenceDeformation, 2);
    const dv = octaves(decalageY, u * frequenceDeformation, v * frequenceDeformation, 2);
    // Écrêtage doux : les sommets et les cuvettes s'aplatissent, chaque foyer garde peu d'anneaux.
    const relief = octaves(hauteur, u + deformation * du, v + deformation * dv, RECETTE.octaves);
    return ecretage * Math.tanh(relief / ecretage) + px * x + py * y;
  };
}

/** Flou gaussien séparable d'une grille (`cols + 1` × `rows + 1` valeurs), bords répliqués ; `sigma` en mailles. */
function flouter(valeurs: Float32Array, cols: number, rows: number, sigma: number): Float32Array {
  const rayon = Math.ceil(3 * sigma);
  const noyau = Array.from({ length: 2 * rayon + 1 }, (_, k) => Math.exp(-((k - rayon) ** 2) / (2 * sigma * sigma)));
  const somme = noyau.reduce((a, b) => a + b, 0);
  const poids = noyau.map((v) => v / somme);
  const pas = cols + 1;
  const passe = (source: Float32Array, horizontal: boolean): Float32Array => {
    const sortie = new Float32Array(source.length);
    for (let y = 0; y <= rows; y++) {
      for (let x = 0; x <= cols; x++) {
        let v = 0;
        for (let k = -rayon; k <= rayon; k++) {
          const xx = horizontal ? Math.min(cols, Math.max(0, x + k)) : x;
          const yy = horizontal ? y : Math.min(rows, Math.max(0, y + k));
          v += poids[k + rayon]! * source[yy * pas + xx]!;
        }
        sortie[y * pas + x] = v;
      }
    }
    return sortie;
  };
  return passe(passe(valeurs, true), false);
}

/**
 * Égalise la pente : champ dont le gradient suit la direction de celui de `valeurs` avec une norme d'une unité de hauteur par unité de
 * longueur, au sens des moindres carrés (équation de Poisson, Neumann au bord, résolue par sur-relaxation à partir du champ remis à
 * l'échelle). Les courbes gardent leur dessin ; leur écartement devient presque constant, et les plateaux deviennent des cônes.
 */
function egaliserPente(valeurs: Float32Array, cols: number, rows: number): Float32Array {
  const pas = cols + 1;
  const nx = new Float32Array(valeurs.length);
  const ny = new Float32Array(valeurs.length);
  const normes: number[] = [];
  for (let y = 0; y <= rows; y++) {
    for (let x = 0; x <= cols; x++) {
      const i = y * pas + x;
      const gx = (valeurs[y * pas + Math.min(cols, x + 1)]! - valeurs[y * pas + Math.max(0, x - 1)]!) / (MAILLE * (x > 0 && x < cols ? 2 : 1));
      const gy = (valeurs[Math.min(rows, y + 1) * pas + x]! - valeurs[Math.max(0, y - 1) * pas + x]!) / (MAILLE * (y > 0 && y < rows ? 2 : 1));
      nx[i] = gx;
      ny[i] = gy;
      if ((x & 7) === 0 && (y & 7) === 0) normes.push(Math.hypot(gx, gy));
    }
  }
  normes.sort((a, b) => a - b);
  const mediane = normes[normes.length >> 1]!;
  const epsilon = 0.02 * mediane;
  for (let i = 0; i < valeurs.length; i++) {
    const n = Math.sqrt(nx[i]! * nx[i]! + ny[i]! * ny[i]! + epsilon * epsilon);
    nx[i] = nx[i]! / n;
    ny[i] = ny[i]! / n;
  }
  // Pour chaque voisin j : φj - φi doit valoir la direction moyenne projetée sur le pas (x_j - x_i). Ces écarts visés sont calculés
  // une fois : `versDroite[i]` entre i et i + 1, `versBas[i]` entre i et i + pas.
  const versDroite = new Float64Array(valeurs.length);
  const versBas = new Float64Array(valeurs.length);
  for (let i = 0; i < valeurs.length; i++) {
    if (i % pas < cols) versDroite[i] = (MAILLE * (nx[i]! + nx[i + 1]!)) / 2;
    if (i + pas < valeurs.length) versBas[i] = (MAILLE * (ny[i]! + ny[i + pas]!)) / 2;
  }
  const phi = Float32Array.from(valeurs, (v) => v / mediane);
  for (let iteration = 0; iteration < ITERATIONS_PENTE; iteration++) {
    for (let y = 0; y <= rows; y++) {
      for (let x = 0; x <= cols; x++) {
        const i = y * pas + x;
        if (x > 0 && x < cols && y > 0 && y < rows) {
          // Point intérieur : quatre voisins, mêmes termes dans le même ordre que le cas général ci-dessous.
          const somme = phi[i + 1]! - versDroite[i]! + (phi[i - 1]! + versDroite[i - 1]!) + (phi[i + pas]! - versBas[i]!) + (phi[i - pas]! + versBas[i - pas]!);
          phi[i] = phi[i]! + RELAXATION * (somme / 4 - phi[i]!);
          continue;
        }
        let somme = 0;
        let voisins = 0;
        if (x < cols) { somme += phi[i + 1]! - versDroite[i]!; voisins++; }
        if (x > 0) { somme += phi[i - 1]! + versDroite[i - 1]!; voisins++; }
        if (y < rows) { somme += phi[i + pas]! - versBas[i]!; voisins++; }
        if (y > 0) { somme += phi[i - pas]! + versBas[i - pas]!; voisins++; }
        phi[i] = phi[i]! + RELAXATION * (somme / voisins - phi[i]!);
      }
    }
  }
  return phi;
}

/**
 * Lissage d'une courbe rééchantillonnée : moyenne binomiale [1, 4, 6, 4, 1] répétée, qui efface les ondulations de quelques sommets
 * sans déplacer les extrémités d'une courbe ouverte (elles restent sur le bord du cadre).
 */
function lisserCourbe(points: Point[], fermee: boolean): Point[] {
  const n = points.length;
  let courant = points;
  for (let passe = 0; passe < PASSES_LISSAGE; passe++) {
    const precedent = courant;
    courant = precedent.map((p, i) => {
      if (!fermee && (i === 0 || i === n - 1)) return p;
      const a = (k: number): Point => precedent[fermee ? (i + k + n) % n : Math.max(0, Math.min(n - 1, i + k))]!;
      // Près d'une extrémité ouverte, le noyau se réduit à [1, 2, 1] pour ne pas tirer la courbe vers le bord.
      const large = fermee || (i > 1 && i < n - 2);
      const coef = large ? [1, 4, 6, 4, 1] : [0, 1, 2, 1, 0];
      const total = large ? 16 : 4;
      return [0, 1].map((c) => coef.reduce((s, w, k) => s + w * a(k - 2)[c]!, 0) / total) as Point;
    });
  }
  return courant;
}

/** Rayon du cercle passant par trois sommets consécutifs (infini s'ils sont alignés). */
function rayonSommets(a: Point, b: Point, c: Point): number {
  const aire2 = Math.abs((b[0] - a[0]) * (c[1] - a[1]) - (b[1] - a[1]) * (c[0] - a[0]));
  if (aire2 < 1e-9) return Infinity;
  return (Math.hypot(b[0] - a[0], b[1] - a[1]) * Math.hypot(c[0] - b[0], c[1] - b[1]) * Math.hypot(c[0] - a[0], c[1] - a[1])) / (2 * aire2);
}

/**
 * Arrondit les pointes : tant qu'un sommet tourne sur un rayon inférieur à `RAYON_MIN`, il est rapproché du milieu de ses voisins.
 * Le bout d'une crête ou d'une vallée, où l'égalisation de la pente laisse une arête vive, recule un peu et s'arrondit ; le reste de
 * la courbe ne bouge pas. La courbe est rééchantillonnée entre deux tours : les sommets resserrés dans une pointe ne faussent pas le rayon.
 */
function limiterCourbure(points: Point[], fermee: boolean): Point[] {
  let courant = points;
  for (let tour = 0; tour < TOURS_COURBURE; tour++) {
    courant = reechantillonner(courant, fermee);
    const n = courant.length;
    let passes = 0;
    for (let corrige = true; corrige && passes < PASSES_COURBURE; passes++) {
      corrige = false;
      for (let i = fermee ? 0 : 1; i < (fermee ? n : n - 1); i++) {
        const a = courant[(i - 1 + n) % n]!;
        const b = courant[i]!;
        const c = courant[(i + 1) % n]!;
        if (rayonSommets(a, b, c) >= RAYON_MIN) continue;
        b[0] += ((a[0] + c[0]) / 2 - b[0]) / 2;
        b[1] += ((a[1] + c[1]) / 2 - b[1]) / 2;
        corrige = true;
      }
    }
    // Une seule passe : rien n'était à corriger après le rééchantillonnage, la courbe est arrondie.
    if (passes === 1) break;
  }
  return courant;
}

/** Chaîne les segments d'un niveau par arête de grille partagée : courbes ouvertes depuis le bord du cadre, puis boucles. */
function chainer(segments: number[]): { points: Point[]; fermee: boolean }[] {
  const n = segments.length / 6;
  const parArete = new Map<number, number[]>();
  for (let i = 0; i < n; i++) {
    for (const arete of [segments[i * 6]!, segments[i * 6 + 3]!]) {
      const liste = parArete.get(arete);
      if (liste) liste.push(i);
      else parArete.set(arete, [i]);
    }
  }
  const vus = new Uint8Array(n);
  const lignes: { points: Point[]; fermee: boolean }[] = [];
  const suivre = (premier: number, depart: number, fermee: boolean): void => {
    const s0 = premier * 6;
    const debutA = segments[s0] === depart;
    const points: Point[] = [debutA ? [segments[s0 + 1]!, segments[s0 + 2]!] : [segments[s0 + 4]!, segments[s0 + 5]!]];
    let arete = depart;
    let courant: number | undefined = premier;
    while (courant !== undefined) {
      vus[courant] = 1;
      const s = courant * 6;
      const versB = segments[s] === arete;
      arete = versB ? segments[s + 3]! : segments[s]!;
      points.push(versB ? [segments[s + 4]!, segments[s + 5]!] : [segments[s + 1]!, segments[s + 2]!]);
      courant = parArete.get(arete)?.find((j) => vus[j] === 0);
    }
    if (fermee) points.pop();
    lignes.push({ points, fermee });
  };
  for (const [arete, indices] of parArete) {
    if (indices.length === 1 && vus[indices[0]!] === 0) suivre(indices[0]!, arete, false);
  }
  for (let i = 0; i < n; i++) if (vus[i] === 0) suivre(i, segments[i * 6]!, true);
  return lignes;
}

/** Rééchantillonne à pas constant (au moins 10 sommets pour une boucle) : le Catmull-Rom uniforme qui suit reste sans boucle parasite. */
function reechantillonner(points: Point[], fermee: boolean): Point[] {
  const source = fermee ? [...points, points[0]!] : points;
  const cumul = [0];
  for (let i = 1; i < source.length; i++) {
    cumul.push(cumul[i - 1]! + Math.hypot(source[i]![0] - source[i - 1]![0], source[i]![1] - source[i - 1]![1]));
  }
  const total = cumul[cumul.length - 1]!;
  const intervalles = Math.max(fermee ? 10 : 1, Math.round(total / PAS_SOMMETS));
  const sortie: Point[] = [];
  let j = 1;
  for (let k = 0; k < (fermee ? intervalles : intervalles + 1); k++) {
    const d = (total * k) / intervalles;
    while (j < source.length - 1 && cumul[j]! < d) j++;
    const a = source[j - 1]!;
    const b = source[j]!;
    const longueur = cumul[j]! - cumul[j - 1]!;
    const t = longueur > 0 ? Math.min(1, Math.max(0, (d - cumul[j - 1]!) / longueur)) : 0;
    sortie.push([a[0] + (b[0] - a[0]) * t, a[1] + (b[1] - a[1]) * t]);
  }
  return sortie;
}

const longueurCourbe = ({ points, fermee }: CourbeIsoligne): number => {
  let l = 0;
  for (let i = 1; i < points.length; i++) l += Math.hypot(points[i]![0] - points[i - 1]![0], points[i]![1] - points[i - 1]![1]);
  if (fermee && points.length > 1) l += Math.hypot(points[0]![0] - points[points.length - 1]![0], points[0]![1] - points[points.length - 1]![1]);
  return l;
};

/** Le point est-il dans le polygone (règle pair-impair) ? */
function contient(polygone: Point[], [x, y]: Point): boolean {
  let dedans = false;
  for (let i = 0, j = polygone.length - 1; i < polygone.length; j = i++) {
    const [xi, yi] = polygone[i]!;
    const [xj, yj] = polygone[j]!;
    if ((yi > y) !== (yj > y) && x < ((xj - xi) * (y - yi)) / (yj - yi) + xi) dedans = !dedans;
  }
  return dedans;
}

/** Un foyer : une boucle qui n'en contient aucune autre, et les boucles qui l'entourent sans entourer un autre foyer. */
export interface FoyerIsolignes {
  /** Nombre de boucles du foyer, la plus intérieure comprise. */
  anneaux: number;
  /** Rangs des niveaux de ces boucles. */
  rangs: number[];
  /** Boucle la plus extérieure du foyer. */
  contour: Point[];
}

/** Foyers du dessin : les lignes fermées, regroupées autour de chaque boucle la plus intérieure. Les lignes ne se croisent pas. */
export function foyersIsolignes(isolignes: Pick<Isolignes, 'niveaux'>): FoyerIsolignes[] {
  const boucles = isolignes.niveaux.flatMap((n) => n.courbes.filter((c) => c.fermee).map((c) => ({ rang: n.rang, points: c.points })));
  const dans = (exterieure: Point[], interieure: Point[]): boolean => exterieure !== interieure && contient(exterieure, interieure[0]!);
  const interieures = boucles.filter((b) => !boucles.some((autre) => dans(b.points, autre.points)));
  return interieures.map((centre) => {
    const anneaux = boucles
      .filter((b) => b === centre || (dans(b.points, centre.points) && interieures.every((i) => i === centre || !dans(b.points, i.points))))
      .sort((a, b) => a.points.length - b.points.length);
    return { anneaux: anneaux.length, rangs: anneaux.map((b) => b.rang), contour: anneaux[anneaux.length - 1]!.points };
  });
}

/** Nombre de foyers qui portent un anneau d'un niveau accentué à la phase donnée. */
export function foyersAccentues(isolignes: Pick<Isolignes, 'niveaux'>, phase: number): number {
  return foyersIsolignes(isolignes).filter((f) => f.rangs.some((r) => r % PAS_ACCENT_ISOLIGNES === phase)).length;
}

/** Part de la longueur totale des courbes portée par les niveaux accentués. */
export function partAccent(isolignes: Pick<Isolignes, 'niveaux'>): number {
  let tout = 0;
  let accent = 0;
  for (const n of isolignes.niveaux) {
    for (const c of n.courbes) {
      const l = longueurCourbe(c);
      tout += l;
      if (n.accent) accent += l;
    }
  }
  return tout > 0 ? accent / tout : 0;
}

/** Valeurs du champ aux cols de la grille : un point dont les huit voisins, pris en tournant, changent au moins quatre fois de côté. */
function valeursCols(valeurs: Float32Array, cols: number, rows: number): number[] {
  const tour: Point[] = [[-1, -1], [0, -1], [1, -1], [1, 0], [1, 1], [0, 1], [-1, 1], [-1, 0]];
  const selles: number[] = [];
  for (let y = 1; y < rows; y++) {
    for (let x = 1; x < cols; x++) {
      const v = valeurs[y * (cols + 1) + x]!;
      let changements = 0;
      for (let k = 0; k < 8; k++) {
        const [ax, ay] = tour[k]!;
        const [bx, by] = tour[(k + 1) % 8]!;
        if ((valeurs[(y + ay) * (cols + 1) + x + ax]! > v) !== (valeurs[(y + by) * (cols + 1) + x + bx]! > v)) changements++;
      }
      if (changements >= 4) selles.push(v);
    }
  }
  return selles;
}

/**
 * Niveaux équidistants, décalés d'une phase commune qui les tient au plus loin des cols, puis chacun écarté d'au moins `ECART_COL`
 * de l'écart entre niveaux de la valeur du col le plus proche.
 */
function niveauxHorsCols(min: number, max: number, nombre: number, selles: number[]): number[] {
  const pas = (max - min) / nombre;
  let phase = 0.5;
  let meilleur = -1;
  for (let essai = 0; essai < 100; essai++) {
    const o = (essai + 0.5) / 100;
    let pire = 0.5;
    for (const s of selles) {
      const f = ((((s - min) / pas - o) % 1) + 1) % 1;
      pire = Math.min(pire, f, 1 - f);
    }
    if (pire > meilleur + 1e-9) {
      meilleur = pire;
      phase = o;
    }
  }
  const niveaux = Array.from({ length: nombre }, (_, rang) => {
    const t = min + (rang + phase) * pas;
    const proches = selles.filter((s) => Math.abs(s - t) < ECART_COL * pas);
    if (proches.length === 0) return t;
    const dessous = proches.filter((s) => s <= t);
    const dessus = proches.filter((s) => s > t);
    if (dessous.length > 0 && dessus.length > 0) return (Math.max(...dessous) + Math.min(...dessus)) / 2;
    return dessus.length > 0 ? Math.min(...dessus) - ECART_COL * pas : Math.max(...dessous) + ECART_COL * pas;
  });
  // Deux niveaux voisins écartés l'un vers l'autre rapprocheraient leurs lignes partout : ils gardent au moins 0,6 écart.
  for (let rang = 1; rang < nombre; rang++) {
    if (niveaux[rang]! - niveaux[rang - 1]! >= 0.6 * pas) continue;
    if (niveaux[rang]! < min + (rang + phase) * pas) niveaux[rang] = niveaux[rang - 1]! + 0.6 * pas;
    else niveaux[rang - 1] = niveaux[rang]! - 0.6 * pas;
  }
  return niveaux;
}

/**
 * Calcule les isolignes : niveaux tenus loin des cols, courbes chaînées puis rééchantillonnées, et la phase des accents : celle qui
 * place un anneau accentué autour de 4 à 5 foyers ou s'en approche le plus, puis dont la part accentuée est la plus proche de
 * `1 / PAS_ACCENT_ISOLIGNES`.
 */
export function calculerIsolignes({ graine = GRAINE_ISOLIGNES, niveaux = NIVEAUX_ISOLIGNES }: OptionsIsolignes = {}): Isolignes {
  const hauteur = creerChamp(graine);
  const cols = Math.round(W / MAILLE);
  const rows = Math.round(H / MAILLE);
  const brut = new Float32Array((cols + 1) * (rows + 1));
  for (let y = 0; y <= rows; y++) {
    for (let x = 0; x <= cols; x++) brut[y * (cols + 1) + x] = hauteur((x * W) / cols, (y * H) / rows);
  }
  // Champ lissé, pente égalisée (écartement presque constant des courbes), puis lissé encore : les courbes extraites sont sans tremblé.
  const valeurs = flouter(egaliserPente(flouter(brut, cols, rows, FLOU_CHAMP), cols, rows), cols, rows, FLOU_FINAL);
  let min = Infinity;
  let max = -Infinity;
  for (const v of valeurs) {
    if (v < min) min = v;
    if (v > max) max = v;
  }
  const resultat: NiveauIsolignes[] = niveauxHorsCols(min, max, niveaux, valeursCols(valeurs, cols, rows)).map((t, rang) => {
    const segments: number[] = [];
    segmentsNiveau(valeurs, cols, rows, W, H, t, (a, ax, ay, b, bx, by) => { segments.push(a, ax, ay, b, bx, by); });
    const courbes = chainer(segments)
      .map(({ points, fermee }) => ({ points: limiterCourbure(lisserCourbe(reechantillonner(points, fermee), fermee), fermee), fermee }))
      // Les îlots dont le rayon tomberait sous 20 unités environ et les bouts de courbe coupés au bord du cadre ne se lisent pas
      // comme des isolignes.
      .filter((c) => longueurCourbe(c) >= (c.fermee ? 130 : 30));
    return { rang, accent: false, courbes };
  });
  let phase = 0;
  let meilleur = -Infinity;
  for (let p = 0; p < PAS_ACCENT_ISOLIGNES; p++) {
    const foyers = foyersAccentues({ niveaux: resultat }, p);
    const essai = { niveaux: resultat.map((n) => ({ ...n, accent: n.rang % PAS_ACCENT_ISOLIGNES === p })) };
    const horsCible = foyers < 4 ? 4 - foyers : Math.max(0, foyers - 5);
    const note = -horsCible * 10 - Math.abs(partAccent(essai) - 1 / PAS_ACCENT_ISOLIGNES) * 100;
    if (note > meilleur) {
      meilleur = note;
      phase = p;
    }
  }
  for (const n of resultat) n.accent = n.rang % PAS_ACCENT_ISOLIGNES === phase;
  return { niveaux: resultat, phase };
}

/** Nombres entiers séparés par des virgules ; un signe moins sert lui-même de séparateur. */
const nombres = (valeurs: number[]): string => valeurs.map(String).join(',').replaceAll(',-', '-');

/**
 * Chemin SVG d'une courbe : Catmull-Rom uniforme (tangente (p2 - p0) / 2) écrit en Bézier cubiques relatives à coordonnées entières.
 * La première est un `c`, les suivantes des `s` : le premier point de contrôle d'un Catmull-Rom est le reflet du second du segment précédent.
 */
export function cheminCourbe({ points, fermee }: CourbeIsoligne): string {
  const p = points.map(([x, y]): Point => [Math.round(x), Math.round(y)]);
  const n = p.length;
  if (n < 2) return '';
  const point = (i: number): Point => p[fermee ? (i + n) % n : Math.max(0, Math.min(n - 1, i))]!;
  let d = `M${nombres(p[0]!)}`;
  const segmentsTotal = fermee ? n : n - 1;
  for (let i = 0; i < segmentsTotal; i++) {
    const [p0, p1, p2, p3] = [point(i - 1), point(i), point(i + 1), point(i + 2)];
    const c2: Point = [Math.round(p2[0] - (p3[0] - p1[0]) / 6), Math.round(p2[1] - (p3[1] - p1[1]) / 6)];
    const relatif = (q: Point): number[] => [q[0] - p1[0], q[1] - p1[1]];
    if (i === 0) {
      const c1: Point = [Math.round(p1[0] + (p2[0] - p0[0]) / 6), Math.round(p1[1] + (p2[1] - p0[1]) / 6)];
      d += `c${nombres([...relatif(c1), ...relatif(c2), ...relatif(p2)])}`;
    } else {
      d += `s${nombres([...relatif(c2), ...relatif(p2)])}`;
    }
  }
  return fermee ? `${d}z` : d;
}

/** Un tracé par niveau (toutes ses courbes dans un seul chemin), avec sa classe : fine ou accentuée. */
export interface TraceIsolignes {
  d: string;
  accent: boolean;
}

/** Tracés des isolignes, niveau par niveau (un niveau sans courbe n'a pas de tracé), du plus bas au plus haut. Déterministes : `scripts/generer-relief.ts` les embarque tels quels. */
export function tracesIsolignes(options: OptionsIsolignes = {}): TraceIsolignes[] {
  return calculerIsolignes(options).niveaux
    .map((n) => ({ d: n.courbes.map(cheminCourbe).join(''), accent: n.accent }))
    .filter((t) => t.d.length > 0);
}
