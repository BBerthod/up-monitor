/**
 * Relief topographique de radiank.com : bruit fBm étiré à 35 degrés, puis courbes de niveau par marching squares.
 * Un champ par valeur de `z` (la dérive lente est l'affaire du composant). Aucun calcul métier ici, décor uniquement.
 */

const lerp = (a: number, b: number, t: number): number => a + (b - a) * t;
const adoucir = (t: number): number => t * t * t * (t * (t * 6 - 15) + 10);

function hash3(ix: number, iy: number, iz: number): number {
  let n = Math.imul(ix, 374761393) ^ Math.imul(iy, 668265263) ^ Math.imul(iz, 144737);
  n = Math.imul(n ^ (n >>> 13), 1274126177);
  return ((n ^ (n >>> 16)) >>> 0) / 4294967296;
}

function bruitValeur(x: number, y: number, z: number): number {
  const x0 = Math.floor(x);
  const y0 = Math.floor(y);
  const z0 = Math.floor(z);
  const tx = adoucir(x - x0);
  const ty = adoucir(y - y0);
  const tz = adoucir(z - z0);
  const x00 = lerp(hash3(x0, y0, z0), hash3(x0 + 1, y0, z0), tx);
  const x10 = lerp(hash3(x0, y0 + 1, z0), hash3(x0 + 1, y0 + 1, z0), tx);
  const x01 = lerp(hash3(x0, y0, z0 + 1), hash3(x0 + 1, y0, z0 + 1), tx);
  const x11 = lerp(hash3(x0, y0 + 1, z0 + 1), hash3(x0 + 1, y0 + 1, z0 + 1), tx);
  return lerp(lerp(x00, x10, ty), lerp(x01, x11, ty), tz);
}

function fbm(x: number, y: number, z: number): number {
  let v = 0;
  let a = 0.5;
  let f = 1;
  let norme = 0;
  for (let i = 0; i < 3; i++) {
    v += a * bruitValeur(x * f, y * f, z + i * 0.13);
    norme += a;
    a *= 0.5;
    f *= 2.03;
  }
  return v / norme;
}

const COS35 = Math.cos((35 * Math.PI) / 180);
const SIN35 = Math.sin((35 * Math.PI) / 180);

function terrain(x: number, y: number, z: number): number {
  const u = (x * COS35 + y * SIN35) * 1.3;
  const v = -x * SIN35 + y * COS35;
  return fbm(u * 1.9, v * 1.9, z);
}

/** Altitudes normalisées entre 0 et 1 sur une grille de (cols + 1) x (rows + 1) points. */
export function champ(cols: number, rows: number, z: number): Float32Array {
  return remplirChamp(new Float32Array((cols + 1) * (rows + 1)), cols, rows, z);
}

/** Comme `champ`, dans un tampon fourni d'au moins (cols + 1) x (rows + 1) cases : le relief vivant le réutilise d'une image à l'autre. */
export function remplirChamp(valeurs: Float32Array, cols: number, rows: number, z: number): Float32Array {
  const n = (cols + 1) * (rows + 1);
  let min = Infinity;
  let max = -Infinity;
  for (let y = 0; y <= rows; y++) {
    for (let x = 0; x <= cols; x++) {
      const v = terrain(x / cols, y / rows, z);
      valeurs[y * (cols + 1) + x] = v;
      if (v < min) min = v;
      if (v > max) max = v;
    }
  }
  const etendue = max - min || 1;
  for (let i = 0; i < n; i++) valeurs[i] = ((valeurs[i] as number) - min) / etendue;
  return valeurs;
}

const seuil = (a: number, b: number, t: number): number => (Math.abs(b - a) < 1e-6 ? 0.5 : (t - a) / (b - a));

/** Trace la courbe de niveau t du champ sur le contexte. */
export function tracerNiveau(
  ctx: Pick<CanvasRenderingContext2D, 'beginPath' | 'moveTo' | 'lineTo' | 'stroke' | 'strokeStyle' | 'globalAlpha' | 'lineWidth'>,
  valeurs: Float32Array,
  cols: number,
  rows: number,
  largeur: number,
  hauteur: number,
  t: number,
  couleur: string,
  epaisseur: number,
  alpha: number,
): void {
  const cw = largeur / cols;
  const ch = hauteur / rows;
  const pas = cols + 1;
  ctx.beginPath();
  ctx.strokeStyle = couleur;
  ctx.globalAlpha = alpha;
  ctx.lineWidth = epaisseur;
  const seg = (ax: number, ay: number, bx: number, by: number): void => {
    ctx.moveTo(ax, ay);
    ctx.lineTo(bx, by);
  };
  for (let y = 0; y < rows; y++) {
    for (let x = 0; x < cols; x++) {
      const v00 = valeurs[y * pas + x] as number;
      const v10 = valeurs[y * pas + x + 1] as number;
      const v01 = valeurs[(y + 1) * pas + x] as number;
      const v11 = valeurs[(y + 1) * pas + x + 1] as number;
      const cas = (v00 >= t ? 1 : 0) | (v10 >= t ? 2 : 0) | (v11 >= t ? 4 : 0) | (v01 >= t ? 8 : 0);
      if (cas === 0 || cas === 15) continue;
      const px = x * cw;
      const py = y * ch;
      const hx = px + cw * seuil(v00, v10, t);
      const hy = py;
      const dx = px + cw;
      const dy = py + ch * seuil(v10, v11, t);
      const bx = px + cw * seuil(v01, v11, t);
      const by = py + ch;
      const gx = px;
      const gy = py + ch * seuil(v00, v01, t);
      switch (cas) {
        case 1: case 14: seg(gx, gy, hx, hy); break;
        case 2: case 13: seg(hx, hy, dx, dy); break;
        case 3: case 12: seg(gx, gy, dx, dy); break;
        case 4: case 11: seg(dx, dy, bx, by); break;
        case 6: case 9: seg(hx, hy, bx, by); break;
        case 7: case 8: seg(gx, gy, bx, by); break;
        case 5: seg(gx, gy, hx, hy); seg(dx, dy, bx, by); break;
        case 10: seg(hx, hy, dx, dy); seg(gx, gy, bx, by); break;
      }
    }
  }
  ctx.stroke();
}

/**
 * Le marching squares de `tracerNiveau` (mêmes cas, mêmes segments, même choix aux cols 5 et 10), sans contexte : chaque segment est remis
 * avec les arêtes de grille qui portent ses extrémités. Arêtes horizontales `y * cols + x`, verticales `(rows + 1) * cols + y * (cols + 1) + x` :
 * deux segments d'un même niveau qui partagent un numéro se suivent. Le relief vivant s'en sert pour chaîner puis lisser ses courbes.
 */
export function segmentsNiveau(
  valeurs: Float32Array,
  cols: number,
  rows: number,
  largeur: number,
  hauteur: number,
  t: number,
  surSegment: (a: number, ax: number, ay: number, b: number, bx: number, by: number) => void,
): void {
  const cw = largeur / cols;
  const ch = hauteur / rows;
  const pas = cols + 1;
  const verticales = (rows + 1) * cols;
  for (let y = 0; y < rows; y++) {
    for (let x = 0; x < cols; x++) {
      const v00 = valeurs[y * pas + x] as number;
      const v10 = valeurs[y * pas + x + 1] as number;
      const v01 = valeurs[(y + 1) * pas + x] as number;
      const v11 = valeurs[(y + 1) * pas + x + 1] as number;
      const cas = (v00 >= t ? 1 : 0) | (v10 >= t ? 2 : 0) | (v11 >= t ? 4 : 0) | (v01 >= t ? 8 : 0);
      if (cas === 0 || cas === 15) continue;
      const px = x * cw;
      const py = y * ch;
      const hx = px + cw * seuil(v00, v10, t);
      const hy = py;
      const dx = px + cw;
      const dy = py + ch * seuil(v10, v11, t);
      const bx = px + cw * seuil(v01, v11, t);
      const by = py + ch;
      const gx = px;
      const gy = py + ch * seuil(v00, v01, t);
      const h = y * cols + x;
      const b = h + cols;
      const g = verticales + y * pas + x;
      const d = g + 1;
      switch (cas) {
        case 1: case 14: surSegment(g, gx, gy, h, hx, hy); break;
        case 2: case 13: surSegment(h, hx, hy, d, dx, dy); break;
        case 3: case 12: surSegment(g, gx, gy, d, dx, dy); break;
        case 4: case 11: surSegment(d, dx, dy, b, bx, by); break;
        case 6: case 9: surSegment(h, hx, hy, b, bx, by); break;
        case 7: case 8: surSegment(g, gx, gy, b, bx, by); break;
        case 5: surSegment(g, gx, gy, h, hx, hy); surSegment(d, dx, dy, b, bx, by); break;
        case 10: surSegment(h, hx, hy, d, dx, dy); surSegment(g, gx, gy, b, bx, by); break;
      }
    }
  }
}

/** Dessine le relief complet (16 niveaux dont un sur cinq plus marqué) à la profondeur `z` du bruit, puis le fondu vers les bords de radiank.com. */
export function dessinerRelief(
  ctx: CanvasRenderingContext2D,
  largeur: number,
  hauteur: number,
  couleurMineure: string,
  couleurMajeure: string,
  z = 0.2,
): void {
  const cellule = largeur < 640 ? 9 : 8;
  const cols = Math.max(24, Math.round(largeur / cellule));
  const rows = Math.max(16, Math.round(hauteur / cellule));
  const valeurs = champ(cols, rows, z);
  ctx.clearRect(0, 0, largeur, hauteur);
  ctx.save();
  const niveaux = 16;
  for (let i = 0; i < niveaux; i++) {
    const t = 0.05 + (0.9 * i) / (niveaux - 1);
    const majeur = i % 5 === 0;
    tracerNiveau(ctx, valeurs, cols, rows, largeur, hauteur, t, majeur ? couleurMajeure : couleurMineure, majeur ? 1.2 : 0.8, majeur ? 0.9 : 0.7);
  }
  ctx.restore();
  // Fondu doux vers les bords : opaque jusqu'à 70 % du rayon, transparent à 105 %.
  ctx.save();
  ctx.globalCompositeOperation = 'destination-in';
  ctx.translate(largeur / 2, hauteur / 2);
  ctx.scale(largeur / 2, hauteur / 2);
  const degrade = ctx.createRadialGradient(0, 0, 0, 0, 0, 1.05);
  degrade.addColorStop(0, 'black');
  degrade.addColorStop(0.7, 'black');
  degrade.addColorStop(1, 'transparent');
  ctx.fillStyle = degrade;
  ctx.fillRect(-1.1, -1.1, 2.2, 2.2);
  ctx.restore();
}

type Point = readonly [number, number];
type Segment = readonly [Point, Point];
const clePoint = ([x, y]: Point): string => `${x.toFixed(6)},${y.toFixed(6)}`;

/** Raccorde les arêtes partagées, d'abord depuis les bords ouverts, puis les boucles. */
function chainer(segments: Segment[]): Point[][] {
  const voisins = new Map<string, number[]>();
  segments.forEach((segment, i) => {
    for (const point of segment) {
      const cle = clePoint(point);
      const liste = voisins.get(cle) ?? [];
      liste.push(i);
      voisins.set(cle, liste);
    }
  });
  const visites = new Set<number>();
  const lignes: Point[][] = [];
  const suivre = (depart: Point, premier: number): void => {
    const ligne = [depart];
    let point = depart;
    let suivant: number | undefined = premier;
    while (suivant !== undefined) {
      visites.add(suivant);
      const [a, b] = segments[suivant]!;
      point = clePoint(a) === clePoint(point) ? b : a;
      ligne.push(point);
      suivant = voisins.get(clePoint(point))?.find((i) => !visites.has(i));
    }
    lignes.push(ligne);
  };
  for (const [cle, indices] of voisins) {
    if (indices.length !== 1 || visites.has(indices[0]!)) continue;
    const segment = segments[indices[0]!]!;
    suivre(clePoint(segment[0]) === cle ? segment[0] : segment[1], indices[0]!);
  }
  segments.forEach(([a], i) => { if (!visites.has(i)) suivre(a, i); });
  return lignes;
}

/** Catmull-Rom de tension 0,3 : tangentes partagées, y compris à la fermeture.
 * Le test géométrique échantillonne le SVG final des 16 niveaux de ce champ fixe. */
function lisser(ligne: Point[]): string {
  const fermee = clePoint(ligne[0]!) === clePoint(ligne[ligne.length - 1]!);
  const source = fermee ? ligne.slice(0, -1) : ligne;
  const points: Point[] = [];
  for (const point of source) {
    const precedent = points[points.length - 1];
    if (!precedent || Math.hypot(point[0] - precedent[0], point[1] - precedent[1]) >= 3) points.push(point);
  }
  if (!fermee && points[points.length - 1] !== source[source.length - 1]) points.push(source[source.length - 1]!);
  if (fermee && points.length > 3) {
    const a = points[0]!;
    const b = points[points.length - 1]!;
    if (Math.hypot(a[0] - b[0], a[1] - b[1]) < 3) points.pop();
  }
  if (points.length < (fermee ? 3 : 2)) return '';
  const n = points.length;
  const point = (i: number): Point => points[fermee ? (i + n) % n : Math.max(0, Math.min(n - 1, i))]!;
  const format = (v: number): string => String(Number(v.toFixed(1)));
  let d = `M${points[0]!.map(format).join(',')}`;
  for (let i = 0; i < (fermee ? n : n - 1); i++) {
    const p0 = point(i - 1);
    const p1 = point(i);
    const p2 = point(i + 1);
    const p3 = point(i + 2);
    d += `C${[
      p1[0] + (p2[0] - p0[0]) * 0.3 / 3, p1[1] + (p2[1] - p0[1]) * 0.3 / 3,
      p2[0] - (p3[0] - p1[0]) * 0.3 / 3, p2[1] - (p3[1] - p1[1]) * 0.3 / 3,
      p2[0], p2[1],
    ].map(format).join(',')}`;
  }
  return d + (fermee ? 'Z' : '');
}

/** 16 niveaux au repère fixe ; l'animation reste entièrement dans le compositeur CSS. */
export function cheminsRelief(): string[] {
  const cols = 100;
  const rows = 70;
  const valeurs = champ(cols, rows, 0.2);
  let segments: Segment[] = [];
  let debut: Point = [0, 0];
  const ctx = {
    beginPath: () => { segments = []; },
    moveTo: (x: number, y: number) => { debut = [x, y]; },
    lineTo: (x: number, y: number) => { segments.push([debut, [x, y]]); },
    stroke: () => undefined,
    strokeStyle: '', globalAlpha: 1, lineWidth: 1,
  };
  return Array.from({ length: 16 }, (_, i) => {
    tracerNiveau(ctx, valeurs, cols, rows, 1440, 1000, 0.05 + 0.9 * i / 15, '', 1, 1);
    return chainer(segments).map(lisser).join('');
  });
}
