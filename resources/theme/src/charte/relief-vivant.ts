/**
 * Relief vivant des pages hors application (voir `docs/adr/0001-relief-vivant.md`) : le champ de bruit et les isolignes de `relief.ts`,
 * recalculés à chaque image à une profondeur qui avance avec le temps, puis tracés sur un canvas 2D.
 * Pur et sans DOM : le même code tourne dans le worker (`relief-vivant.worker.ts`) et, en repli, sur le fil principal (`relief-vivant-pilote.ts`).
 * Décor uniquement, aucun calcul métier ici.
 */
import { remplirChamp, segmentsNiveau } from './relief';

/** Pas de la grille d'échantillonnage, en pixels CSS. */
export const PAS_GRILLE = 12;
/** Nombre de courbes de niveau, dont une sur cinq plus marquée (comme `ReliefTopo`). */
export const NIVEAUX_RELIEF = 16;
/** Cadence du dessin, par minuterie. */
export const IMAGES_PAR_SECONDE = 8;
/** Plafond de la densité de pixels du canvas. */
export const DENSITE_MAX = 1.5;
/** Profondeur du bruit à l'instant 0 : celle du tracé fixe (`relief-fixe.svg`), la première image reprend donc le même dessin. */
export const GRAINE_RELIEF = 0.2;
/** Avancée de la profondeur par seconde : une unité en 80 s, la moitié de la vitesse du relief de radiank.com, plus calme pour un fond. */
export const VITESSE_RELIEF = 0.0125;
/**
 * Débord du tracé fixe de chaque côté de l'écran (`.relief-ondulation`, `inset: -60px` dans `relief.css`) : `ReliefTopo` étire son `viewBox`
 * sur l'écran et ce débord. Le champ est calculé sur le même cadre élargi, d'où la même densité de courbes que le tracé fixe à toute taille.
 */
export const DEBORD_RELIEF = 60;

export interface OptionsReliefVivant {
  /** Pas de la grille en pixels CSS (12 par défaut). */
  pas?: number | undefined;
  /** Nombre de courbes de niveau (16 par défaut). */
  niveaux?: number | undefined;
  /** Profondeur de départ du bruit (0,2 par défaut) : même graine et même instant donnent les mêmes isolignes. */
  graine?: number | undefined;
}

/** Isolignes d'une image. L'objet et ses tampons sont réutilisés d'une image à l'autre : les lire avant le calcul suivant. */
export interface IsolignesRelief {
  largeur: number;
  hauteur: number;
  /** Mailles de la grille, qui couvre l'écran et `DEBORD_RELIEF` de chaque côté. */
  cols: number;
  rows: number;
  niveaux: number;
  /** Segments bruts du marching squares en pixels CSS (origine au coin de l'écran, débord en coordonnées négatives ou au-delà de la taille), quatre nombres par segment (x1, y1, x2, y2), niveau après niveau. Seul le début du tampon est rempli. */
  segments: Float32Array;
  /** Les segments du niveau `i` vont de `debuts[i]` à `debuts[i + 1]` (en nombre de segments). */
  debuts: Uint32Array;
  /** Les mêmes segments chaînés en courbes : sommets en pixels CSS, deux nombres par sommet (x, y), courbe après courbe. */
  sommets: Float32Array;
  /** La courbe `k` va du sommet `courbes[k]` au sommet `courbes[k + 1]` (exclu). */
  courbes: Uint32Array;
  /** 1 si la courbe `k` est une boucle (son dernier sommet rejoint le premier, qui n'est pas répété), 0 si elle s'arrête au bord de la grille. */
  fermees: Uint8Array;
  /** Les courbes du niveau `i` vont de `debutsCourbes[i]` à `debutsCourbes[i + 1]`. */
  debutsCourbes: Uint32Array;
}

/** Altitude de la courbe `i` sur `n`, entre 0,05 et 0,95 comme le tracé fixe. */
const altitude = (i: number, n: number): number => (n > 1 ? 0.05 + (0.9 * i) / (n - 1) : 0.5);

/** Le tampon s'il suffit, sinon un plus grand (au moins le double) qui reprend son contenu. */
function agrandir<T extends Float32Array | Int32Array | Uint32Array | Uint8Array>(tampon: T, taille: number): T {
  if (taille <= tampon.length) return tampon;
  const plus = new (tampon.constructor as new (n: number) => T)(Math.max(taille, tampon.length * 2));
  plus.set(tampon);
  return plus;
}

/**
 * Prépare le calcul des isolignes : renvoie la fonction qui, pour une taille en pixels CSS et un instant `t` en secondes,
 * échantillonne le champ sur la grille, extrait les segments de chaque niveau puis les chaîne en courbes, ouvertes d'abord
 * (depuis les bords de la grille), boucles ensuite, comme le tracé fixe. Les tampons ne sont réalloués que lorsqu'ils grandissent.
 */
export function creerCalculRelief({ pas = PAS_GRILLE, niveaux = NIVEAUX_RELIEF, graine = GRAINE_RELIEF }: OptionsReliefVivant = {}): (largeur: number, hauteur: number, t: number) => IsolignesRelief {
  let valeurs = new Float32Array(0);
  const isolignes: IsolignesRelief = {
    largeur: 0, hauteur: 0, cols: 0, rows: 0, niveaux,
    segments: new Float32Array(16_384), debuts: new Uint32Array(niveaux + 1),
    sommets: new Float32Array(16_384), courbes: new Uint32Array(1024), fermees: new Uint8Array(1024), debutsCourbes: new Uint32Array(niveaux + 1),
  };
  // Par arête de la grille : les deux segments du niveau en cours qui la touchent (-1 sinon) et le point où la courbe la coupe.
  let voisinA = new Int32Array(0);
  let voisinB = new Int32Array(0);
  let pointX = new Float32Array(0);
  let pointY = new Float32Array(0);
  // Par segment : ses deux arêtes, et s'il est déjà pris dans une courbe.
  let aretes = new Int32Array(8192);
  let pris = new Uint8Array(4096);
  let nSegments = 0;
  let nSommets = 0;
  let nCourbes = 0;

  // Les points arrivent dans le repère du cadre élargi : on les ramène à celui de l'écran.
  const surSegment = (a: number, ax: number, ay: number, b: number, bx: number, by: number): void => {
    isolignes.segments = agrandir(isolignes.segments, nSegments * 4 + 4);
    aretes = agrandir(aretes, nSegments * 2 + 2);
    pris = agrandir(pris, nSegments + 1);
    const s = isolignes.segments;
    s[nSegments * 4] = ax - DEBORD_RELIEF;
    s[nSegments * 4 + 1] = ay - DEBORD_RELIEF;
    s[nSegments * 4 + 2] = bx - DEBORD_RELIEF;
    s[nSegments * 4 + 3] = by - DEBORD_RELIEF;
    aretes[nSegments * 2] = a;
    aretes[nSegments * 2 + 1] = b;
    pris[nSegments] = 0;
    pointX[a] = ax - DEBORD_RELIEF;
    pointY[a] = ay - DEBORD_RELIEF;
    pointX[b] = bx - DEBORD_RELIEF;
    pointY[b] = by - DEBORD_RELIEF;
    if ((voisinA[a] as number) < 0) voisinA[a] = nSegments;
    else voisinB[a] = nSegments;
    if ((voisinA[b] as number) < 0) voisinA[b] = nSegments;
    else voisinB[b] = nSegments;
    nSegments++;
  };
  const ajouterSommet = (arete: number): void => {
    isolignes.sommets = agrandir(isolignes.sommets, nSommets * 2 + 2);
    isolignes.sommets[nSommets * 2] = pointX[arete] as number;
    isolignes.sommets[nSommets * 2 + 1] = pointY[arete] as number;
    nSommets++;
  };
  // Suit la courbe qui part de l'arête `arete` par le segment `s`, jusqu'au bord de la grille ou jusqu'au retour à l'arête de départ.
  const suivre = (arete: number, s: number): void => {
    isolignes.courbes = agrandir(isolignes.courbes, nCourbes + 2);
    isolignes.fermees = agrandir(isolignes.fermees, nCourbes + 1);
    isolignes.courbes[nCourbes] = nSommets;
    const depart = arete;
    let fermee = 0;
    ajouterSommet(arete);
    for (;;) {
      pris[s] = 1;
      arete = aretes[s * 2] === arete ? (aretes[s * 2 + 1] as number) : (aretes[s * 2] as number);
      if (arete === depart) {
        fermee = 1;
        break;
      }
      ajouterSommet(arete);
      const suivant = voisinA[arete] === s ? (voisinB[arete] as number) : (voisinA[arete] as number);
      if (suivant < 0 || pris[suivant] === 1) break;
      s = suivant;
    }
    isolignes.fermees[nCourbes] = fermee;
    nCourbes++;
  };

  return (largeur, hauteur, t) => {
    const largeurCadre = largeur + 2 * DEBORD_RELIEF;
    const hauteurCadre = hauteur + 2 * DEBORD_RELIEF;
    const cols = Math.max(1, Math.ceil(largeurCadre / pas));
    const rows = Math.max(1, Math.ceil(hauteurCadre / pas));
    const points = (cols + 1) * (rows + 1);
    if (valeurs.length < points) valeurs = new Float32Array(points);
    const nAretes = (rows + 1) * cols + rows * (cols + 1);
    if (voisinA.length < nAretes) {
      voisinA = new Int32Array(nAretes).fill(-1);
      voisinB = new Int32Array(nAretes).fill(-1);
      pointX = new Float32Array(nAretes);
      pointY = new Float32Array(nAretes);
    }
    remplirChamp(valeurs, cols, rows, graine + t * VITESSE_RELIEF);
    nSegments = 0;
    nSommets = 0;
    nCourbes = 0;
    for (let i = 0; i < niveaux; i++) {
      const premier = nSegments;
      isolignes.debuts[i] = premier;
      isolignes.debutsCourbes[i] = nCourbes;
      segmentsNiveau(valeurs, cols, rows, largeurCadre, hauteurCadre, altitude(i, niveaux), surSegment);
      // Courbes ouvertes d'abord : une arête touchée par un seul segment est au bord de la grille.
      for (let s = premier; s < nSegments; s++) {
        if (pris[s] === 1) continue;
        const a = aretes[s * 2] as number;
        const b = aretes[s * 2 + 1] as number;
        if ((voisinB[a] as number) < 0) suivre(a, s);
        else if ((voisinB[b] as number) < 0) suivre(b, s);
      }
      for (let s = premier; s < nSegments; s++) if (pris[s] === 0) suivre(aretes[s * 2] as number, s);
      // Les arêtes du niveau sont remises à vide pour le suivant, sans parcourir toute la grille.
      for (let k = premier * 2; k < nSegments * 2; k++) {
        voisinA[aretes[k] as number] = -1;
        voisinB[aretes[k] as number] = -1;
      }
    }
    isolignes.debuts[niveaux] = nSegments;
    isolignes.debutsCourbes[niveaux] = nCourbes;
    isolignes.courbes[nCourbes] = nSommets;
    isolignes.largeur = largeur;
    isolignes.hauteur = hauteur;
    isolignes.cols = cols;
    isolignes.rows = rows;
    return isolignes;
  };
}

/** Le strict nécessaire d'un contexte 2D : `CanvasRenderingContext2D` et `OffscreenCanvasRenderingContext2D` conviennent. */
export type ContexteRelief = Pick<
  CanvasRenderingContext2D,
  'beginPath' | 'moveTo' | 'lineTo' | 'quadraticCurveTo' | 'stroke' | 'clearRect' | 'setTransform' | 'strokeStyle' | 'globalAlpha' | 'lineWidth' | 'lineCap'
>;

/** Écart minimal entre deux sommets tracés, comme le lissage du tracé fixe : deux sommets plus proches, laissés par une courbe qui frôle un nœud de la grille, feraient un coude. */
const ECART_MIN = 3;

/**
 * Trace la courbe `debut`–`fin` par les milieux de ses segments : chaque sommet retenu est le point de contrôle d'une quadratique
 * qui va du milieu du segment précédent au milieu du suivant, d'où une tangente continue, sans angle. Une courbe ouverte part de
 * son premier sommet et finit sur son dernier ; une boucle de moins de trois sommets retenus (îlot de quelques pixels) n'est pas tracée,
 * comme dans le tracé fixe.
 */
function tracerCourbe(ctx: ContexteRelief, p: Float32Array, debut: number, fin: number, fermee: boolean): void {
  const x0 = p[debut * 2] as number;
  const y0 = p[debut * 2 + 1] as number;
  let px = x0;
  let py = y0;
  let x1 = 0;
  let y1 = 0;
  let retenus = 1;
  const ecart = ECART_MIN * ECART_MIN;
  if (!fermee) ctx.moveTo(x0, y0);
  for (let i = debut + 1; i < fin; i++) {
    const x = p[i * 2] as number;
    const y = p[i * 2 + 1] as number;
    if (fermee ? (x - x0) ** 2 + (y - y0) ** 2 < ecart || (x - px) ** 2 + (y - py) ** 2 < ecart : i < fin - 1 && (x - px) ** 2 + (y - py) ** 2 < ecart) continue;
    if (retenus === 1) {
      x1 = x;
      y1 = y;
    } else {
      if (fermee && retenus === 2) ctx.moveTo((x0 + x1) / 2, (y0 + y1) / 2);
      ctx.quadraticCurveTo(px, py, (px + x) / 2, (py + y) / 2);
    }
    px = x;
    py = y;
    retenus++;
  }
  if (!fermee) {
    ctx.lineTo(px, py);
    return;
  }
  if (retenus < 3) return;
  ctx.quadraticCurveTo(px, py, (px + x0) / 2, (py + y0) / 2);
  ctx.quadraticCurveTo(x0, y0, (x0 + x1) / 2, (y0 + y1) / 2);
}

/** Lueur de `ReliefTopo` : largeur en pixels CSS, courbe ordinaire puis courbe marquée, et opacité. */
const LUEUR_MINEURE = 3;
const LUEUR_MAJEURE = 4;
const ALPHA_LUEUR = 0.22;
/**
 * Trait : largeur en pixels CSS et opacité, avant `--relief-opacite`. Le SVG fixe trace 0,8 et 1,2 px à 0,82 et 1 sans mise à l'échelle
 * (`vector-effect="non-scaling-stroke"`), mais la page adoucit son calque animé : mesuré à 1440 x 900, son trait s'étale sur 3 px à mi-hauteur
 * au lieu de 2. Un trait plus large et plus pâle redonne cet étalement à quantité de couleur voisine.
 */
const TRAIT_MINEUR = 1.8;
const TRAIT_MAJEUR = 2.2;
const ALPHA_TRAIT_MINEUR = 0.31;
const ALPHA_TRAIT_MAJEUR = 0.46;

/** Taille en pixels CSS, densité de pixels, couleur du trait (`--trait-relief`) et opacité d'ensemble (`--relief-opacite`). */
export interface ApparenceRelief {
  largeur: number;
  hauteur: number;
  densite: number;
  couleur: string;
  opacite: number;
}

/**
 * Efface puis trace les courbes lissées comme `ReliefTopo` : une lueur large et faible, puis le trait, plus marqués une courbe sur cinq.
 * Le canvas fait `largeur x densite` pixels ; on dessine en pixels CSS. Sans couleur (jetons absents), le canvas reste vide.
 */
export function dessinerReliefVivant(ctx: ContexteRelief, apparence: ApparenceRelief, isolignes: IsolignesRelief): void {
  const { largeur, hauteur, densite, couleur, opacite } = apparence;
  ctx.setTransform(densite, 0, 0, densite, 0, 0);
  ctx.clearRect(0, 0, largeur, hauteur);
  if (!couleur || opacite <= 0) return;
  ctx.strokeStyle = couleur;
  ctx.lineCap = 'round';
  const { sommets, courbes, fermees } = isolignes;
  for (let i = 0; i < isolignes.niveaux; i++) {
    const fin = isolignes.debutsCourbes[i + 1] as number;
    let k = isolignes.debutsCourbes[i] as number;
    if (k === fin) continue;
    const majeur = i % 5 === 0;
    ctx.beginPath();
    for (; k < fin; k++) tracerCourbe(ctx, sommets, courbes[k] as number, courbes[k + 1] as number, fermees[k] === 1);
    // Le même chemin sert deux fois : lueur, puis trait.
    const lueur = ALPHA_LUEUR * opacite;
    ctx.globalAlpha = lueur;
    ctx.lineWidth = majeur ? LUEUR_MAJEURE : LUEUR_MINEURE;
    ctx.stroke();
    // Dans le SVG fixe, `--relief-opacite` est une opacité de groupe : le trait sur sa lueur couvre `opacite x (1 - (1 - 0,22) x (1 - alpha))`.
    // Le canvas empile les alphas des deux passes ; le trait prend l'alpha qui redonne cette couverture.
    const couverture = opacite * (1 - (1 - ALPHA_LUEUR) * (1 - (majeur ? ALPHA_TRAIT_MAJEUR : ALPHA_TRAIT_MINEUR)));
    ctx.globalAlpha = 1 - (1 - couverture) / (1 - lueur);
    ctx.lineWidth = majeur ? TRAIT_MAJEUR : TRAIT_MINEUR;
    ctx.stroke();
  }
  ctx.globalAlpha = 1;
}

/** Ce sur quoi on dessine : un `HTMLCanvasElement` sur le fil principal, un `OffscreenCanvas` transféré dans le worker. */
export interface ToileRelief {
  width: number;
  height: number;
  getContext(type: '2d'): ContexteRelief | null;
}

/** Messages du pilote vers le dessinateur, identiques pour le worker et pour le repli sur le fil principal. */
export type MessageRelief =
  | ({ type: 'demarrer'; toile: ToileRelief; anime: boolean } & ApparenceRelief)
  | { type: 'pause' }
  | { type: 'reprendre' }
  | { type: 'redimensionner'; largeur: number; hauteur: number; densite: number }
  | { type: 'couleur'; couleur: string; opacite: number }
  | { type: 'arreter' };

/** Message du worker vers le pilote : la toile transférée ne donne pas de contexte 2D. */
export interface EchecRelief {
  type: 'echec';
}

/**
 * Dessinateur piloté par messages. `demarrer` dessine une image, puis, si `anime`, une image tous les huitièmes de seconde par minuterie ;
 * `pause` arrête la minuterie, `reprendre` la relance ; `redimensionner` et `couleur` redessinent aussitôt, même en pause ; `arreter` retire tout.
 * Le temps n'avance qu'avec les images dessinées : la reprise repart là où la pause s'était arrêtée.
 * `surEchec` est appelée si la toile ne donne pas de contexte 2D.
 */
export function creerRecepteurRelief(surEchec: () => void = () => undefined, options: OptionsReliefVivant = {}): (message: MessageRelief) => void {
  const calculer = creerCalculRelief(options);
  let ctx: ContexteRelief | null = null;
  let toile: ToileRelief | null = null;
  let apparence: ApparenceRelief = { largeur: 0, hauteur: 0, densite: 1, couleur: '', opacite: 1 };
  let anime = false;
  let enPause = false;
  let image = 0;
  let minuterie: ReturnType<typeof setInterval> | undefined;

  const dessiner = (): void => {
    if (!ctx || apparence.largeur <= 0 || apparence.hauteur <= 0) return;
    dessinerReliefVivant(ctx, apparence, calculer(apparence.largeur, apparence.hauteur, image / IMAGES_PAR_SECONDE));
  };
  const dimensionner = (): void => {
    if (!toile) return;
    toile.width = Math.max(1, Math.round(apparence.largeur * apparence.densite));
    toile.height = Math.max(1, Math.round(apparence.hauteur * apparence.densite));
  };
  const cadencer = (): void => {
    if (minuterie !== undefined || !ctx || !anime || enPause) return;
    minuterie = setInterval(() => {
      image++;
      dessiner();
    }, 1000 / IMAGES_PAR_SECONDE);
  };
  const stopper = (): void => {
    if (minuterie !== undefined) clearInterval(minuterie);
    minuterie = undefined;
  };

  return (message) => {
    switch (message.type) {
      case 'demarrer': {
        if (ctx) return;
        let contexte: ContexteRelief | null = null;
        try {
          contexte = message.toile.getContext('2d');
        } catch {
          contexte = null;
        }
        if (!contexte) {
          surEchec();
          return;
        }
        ctx = contexte;
        toile = message.toile;
        const { largeur, hauteur, densite, couleur, opacite } = message;
        apparence = { largeur, hauteur, densite, couleur, opacite };
        anime = message.anime;
        dimensionner();
        dessiner();
        cadencer();
        return;
      }
      case 'pause':
        enPause = true;
        stopper();
        return;
      case 'reprendre':
        enPause = false;
        cadencer();
        return;
      case 'redimensionner':
        apparence = { ...apparence, largeur: message.largeur, hauteur: message.hauteur, densite: message.densite };
        dimensionner();
        dessiner();
        return;
      case 'couleur':
        apparence = { ...apparence, couleur: message.couleur, opacite: message.opacite };
        dessiner();
        return;
      case 'arreter':
        stopper();
        ctx = null;
        toile = null;
    }
  };
}
