/** Outils de couleur pour vérifier une palette : simulation de la deutéranopie et de la protanopie, distance perceptuelle. */

const lin = (c: number): number => (c <= 0.04045 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4);
const gam = (c: number): number => (c <= 0.0031308 ? 12.92 * c : 1.055 * c ** (1 / 2.4) - 0.055);
const aRgb = (hex: string): [number, number, number] => [1, 3, 5].map((i) => lin(parseInt(hex.slice(i, i + 2), 16) / 255)) as [number, number, number];
const deHex = (rgb: readonly number[]): string =>
  `#${rgb.map((x) => Math.round(Math.max(0, Math.min(1, gam(Math.max(0, Math.min(1, x))))) * 255).toString(16).padStart(2, '0')).join('')}`;

/** Matrice de Machado, Oliveira et Fernandes (2009), deutéranopie complète, appliquée en RGB linéaire. */
const DEUTERANOPIE: readonly (readonly [number, number, number])[] = [
  [0.367322, 0.860646, -0.227968],
  [0.280085, 0.672501, 0.047413],
  [-0.01182, 0.04294, 0.968881],
];

/** Couleur `#rrggbb` telle que la perçoit une personne deutéranope. */
export function simulerDeuteranopie(hex: string): string {
  const [r, g, b] = aRgb(hex);
  return deHex(DEUTERANOPIE.map((l) => l[0] * r + l[1] * g + l[2] * b));
}

/** Matrice de Machado, Oliveira et Fernandes (2009), protanopie complète, appliquée en RGB linéaire. */
const PROTANOPIE: readonly (readonly [number, number, number])[] = [
  [0.152286, 1.052583, -0.204868],
  [0.114503, 0.786281, 0.099216],
  [-0.003882, -0.048116, 1.051998],
];

/** Couleur `#rrggbb` telle que la perçoit une personne protanope. */
export function simulerProtanopie(hex: string): string {
  const [r, g, b] = aRgb(hex);
  return deHex(PROTANOPIE.map((l) => l[0] * r + l[1] * g + l[2] * b));
}

function enLab(hex: string): [number, number, number] {
  const [r, g, b] = aRgb(hex);
  const x = (0.4124 * r + 0.3576 * g + 0.1805 * b) / 0.95047;
  const y = 0.2126 * r + 0.7152 * g + 0.0722 * b;
  const z = (0.0193 * r + 0.1192 * g + 0.9505 * b) / 1.08883;
  const f = (t: number): number => (t > 0.008856 ? Math.cbrt(t) : 7.787 * t + 16 / 116);
  return [116 * f(y) - 16, 500 * (f(x) - f(y)), 200 * (f(y) - f(z))];
}

/** Distance CIE76 (Lab) entre deux couleurs `#rrggbb` : environ 2,3 pour une différence à peine visible. */
export function distanceCouleurs(a: string, b: string): number {
  const [l1, a1, b1] = enLab(a);
  const [l2, a2, b2] = enLab(b);
  return Math.hypot(l1 - l2, a1 - a2, b1 - b2);
}

/** Couleur `#rrggbb` en OKLCH (Ottosson, 2020) : clarté de 0 à 1, chroma, teinte en degrés. */
export function versOklch(hex: string): [number, number, number] {
  const [r, g, b] = aRgb(hex);
  const l = Math.cbrt(0.4122214708 * r + 0.5363325363 * g + 0.0514459929 * b);
  const m = Math.cbrt(0.2119034982 * r + 0.6806995451 * g + 0.1073969566 * b);
  const s = Math.cbrt(0.0883024619 * r + 0.2817188376 * g + 0.6299787005 * b);
  const a = 1.9779984951 * l - 2.428592205 * m + 0.4505937099 * s;
  const bb = 0.0259040371 * l + 0.7827717662 * m - 0.808675766 * s;
  return [0.2104542553 * l + 0.793617785 * m - 0.0040720468 * s, Math.hypot(a, bb), ((Math.atan2(bb, a) * 180) / Math.PI + 360) % 360];
}

/** OKLCH vers `#rrggbb`. Hors du gamut sRGB, la chroma baisse jusqu'à y entrer, à clarté et teinte constantes. */
export function depuisOklch(L: number, C: number, H: number): string {
  const lineaire = (c: number): number[] => {
    const a = c * Math.cos((H * Math.PI) / 180);
    const b = c * Math.sin((H * Math.PI) / 180);
    const l = (L + 0.3963377774 * a + 0.2158037573 * b) ** 3;
    const m = (L - 0.1055613458 * a - 0.0638541728 * b) ** 3;
    const s = (L - 0.0894841775 * a - 1.291485548 * b) ** 3;
    return [4.0767416621 * l - 3.3077115913 * m + 0.2309699292 * s, -1.2684380046 * l + 2.6097574011 * m - 0.3413193965 * s, -0.0041960863 * l - 0.7034186147 * m + 1.707614701 * s];
  };
  let c = Math.max(0, C);
  while (c > 0 && lineaire(c).some((x) => x < -0.0005 || x > 1.0005)) c = Math.max(0, c - 0.002);
  return deHex(lineaire(c));
}
