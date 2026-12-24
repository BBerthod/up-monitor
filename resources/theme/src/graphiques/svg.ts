/** Géométrie sans DOM. Toutes les coordonnées sont en pixels ; les dates sont en ms UTC. */
export type Point = { x: number; y: number };
export type Serie = {
  cle: string;
  nom: string;
  couleur?: string;
  epaisseur?: number;
  aire?: boolean;
};
export type Donnee = {
  nom: string;
  valeurs: Record<string, number | null | undefined>;
  debut?: number;
  fin?: number;
  serie?: string;
  avancement?: number;
  couleur?: string;
};
/** Position sur l’axe X du graphique en aires : index de donnée (décimale permise) ou `nom` d’une donnée. */
export type PositionX = number | string;
/** Période de `debut` à `fin` inclus, dessinée derrière l’aire. */
export type Periode = { debut: PositionX; fin: PositionX; libelle?: string | undefined };
/** Événement ponctuel, tracé en ligne verticale fine. */
export type Repere = { position: PositionX; libelle: string };
export type TextesGraphique = {
  repere: (position: string, libelle: string) => string;
  periode: (etendue: string, libelle: string) => string;
  entre: (avant: string, apres: string) => string;
  aucuneDonnee: string;
  legende: string;
  aujourdhui: string;
  aujourdhuiCourt: string;
  datesInvalides: string;
  valeurManquante: string;
  resumeSparkline: (serie: string, min: string, max: string, derniere: string) => string;
};
export const TEXTES_GRAPHIQUE: TextesGraphique = {
  repere: (position, libelle) => (libelle ? `Repère ${position} : ${libelle}` : `Repère ${position}`),
  periode: (etendue, libelle) => `Période ${etendue} : ${libelle}`,
  entre: (avant, apres) => `entre ${avant} et ${apres}`,
  aucuneDonnee: 'Aucune donnée',
  legende: 'Légende',
  aujourdhui: "Aujourd'hui",
  aujourdhuiCourt: 'Auj.',
  datesInvalides: 'Dates invalides',
  valeurManquante: 'sans valeur',
  resumeSparkline: (serie, min, max, derniere) => `${serie} : de ${min} à ${max}, dernière valeur ${derniere}`,
};
export function textesGraphique(textes?: Partial<TextesGraphique>): TextesGraphique {
  if (!textes) return TEXTES_GRAPHIQUE;
  return {
    repere: textes.repere ?? TEXTES_GRAPHIQUE.repere,
    periode: textes.periode ?? TEXTES_GRAPHIQUE.periode,
    entre: textes.entre ?? TEXTES_GRAPHIQUE.entre,
    aucuneDonnee: textes.aucuneDonnee ?? TEXTES_GRAPHIQUE.aucuneDonnee,
    legende: textes.legende ?? TEXTES_GRAPHIQUE.legende,
    aujourdhui: textes.aujourdhui ?? TEXTES_GRAPHIQUE.aujourdhui,
    aujourdhuiCourt: textes.aujourdhuiCourt ?? TEXTES_GRAPHIQUE.aujourdhuiCourt,
    datesInvalides: textes.datesInvalides ?? TEXTES_GRAPHIQUE.datesInvalides,
    valeurManquante: textes.valeurManquante ?? TEXTES_GRAPHIQUE.valeurManquante,
    resumeSparkline: textes.resumeSparkline ?? TEXTES_GRAPHIQUE.resumeSparkline,
  };
}
export type GraphProps = {
  donnees: readonly Donnee[];
  series: readonly Serie[];
  hauteur?: number | undefined;
  formatValeur?: ((valeur: number) => string) | undefined;
  libelle?: string | undefined;
  aujourdHui?: number | undefined;
  libelleTotal?: string | undefined;
  texteCentre?: string | undefined;
  periodes?: readonly Periode[] | undefined;
  reperes?: readonly Repere[] | undefined;
  minY?: number | undefined;
  maxY?: number | undefined;
  legende?: boolean | undefined;
  textes?: Partial<TextesGraphique> | undefined;
};
export type Genre = 'aire' | 'beignet' | 'barres' | 'horizontal' | 'sparkline' | 'flux' | 'gantt' | 'jauge';
export type Forme = {
  tag: 'path' | 'rect' | 'circle' | 'line';
  attrs: Record<string, string | number>;
  texte?: string;
  ancre?: Point;
  degrade?: number;
  categorie?: number;
};
export type Etiquette = {
  texte: string;
  x: number;
  y: number;
  /** `ancre` : centré sur `x` par le navigateur, serré contre `limites` seulement s’il déborde. */
  alignement?: 'gauche' | 'droite' | 'ancre';
  classe?: string;
  couleur?: string;
  /** Bords gauche et droit permis, en pixels ; au-delà de leur écart, le navigateur abrège par une ellipse. */
  limites?: readonly [number, number];
};
export type Dessin = {
  formes: Forme[];
  etiquettes: Etiquette[];
  w: number;
  h: number;
  ticks: number[];
  margeGauche?: number;
};

export function echelle(min: number, max: number, debut: number, fin: number) {
  return (valeur: number) => max === min
    ? (debut + fin) / 2
    : debut + (valeur - min) / (max - min) * (fin - debut);
}

/** Pas 1/2/5, avec bornes extérieures afin de ne pas couper les extrêmes. */
export function ticks(min: number, max: number, nombre = 4): number[] {
  if (!Number.isFinite(min) || !Number.isFinite(max) || nombre < 1) return [];
  if (max < min) [min, max] = [max, min];
  if (max === min) {
    const marge = Math.abs(min) * .1 || 1;
    min -= marge;
    max += marge;
  }
  const brut = (max - min) / nombre;
  const puissance = 10 ** Math.floor(Math.log10(brut));
  const pas = ([1, 2, 5, 10].find(facteur => facteur * puissance >= brut) ?? 10) * puissance;
  const resultat: number[] = [];
  for (let index = Math.floor(min / pas); index <= Math.ceil(max / pas); index++) {
    resultat.push(Number((index * pas).toPrecision(12)));
  }
  return resultat;
}

/**
 * Même tension (.18) que la maquette ; les extrémités répètent leur voisin. `limites` (haut, bas) borne les points
 * de contrôle en y : la courbe reste dans leur enveloppe, donc dans l’axe.
 */
export function lisse(points: readonly Point[], limites?: readonly [number, number]): string {
  if (!points.length) return '';
  const borner = (y: number) => limites ? Math.max(limites[0], Math.min(limites[1], y)) : y;
  let chemin = `M${points[0]!.x},${points[0]!.y}`;
  for (let index = 0; index < points.length - 1; index++) {
    const precedent = points[index - 1] ?? points[index]!;
    const debut = points[index]!;
    const fin = points[index + 1]!;
    const suivant = points[index + 2] ?? fin;
    const controle1 = {
      x: debut.x + (fin.x - precedent.x) * .18,
      y: borner(debut.y + (fin.y - precedent.y) * .18),
    };
    const controle2 = {
      x: fin.x - (suivant.x - debut.x) * .18,
      y: borner(fin.y - (suivant.y - debut.y) * .18),
    };
    chemin += `C${controle1.x},${controle1.y} ${controle2.x},${controle2.y} ${fin.x},${fin.y}`;
  }
  return chemin;
}

export function aire(points: readonly Point[], base: number, limites?: readonly [number, number]): string {
  if (!points.length) return '';
  return `${lisse(points, limites)}L${points.at(-1)!.x},${base}L${points[0]!.x},${base}Z`;
}

/** L'écart est soustrait à chaque arc, sans créer un segment pour une valeur nulle. */
export function arcs(valeurs: readonly number[], rayon = 48, ecart = 3) {
  const positives = valeurs.map(nombre => Number.isFinite(nombre) ? Math.max(0, nombre) : 0);
  const total = positives.reduce((somme, nombre) => somme + nombre, 0);
  const circonference = 2 * Math.PI * rayon;
  let offset = 0;
  const ecartEffectif = positives.filter(nombre => nombre > 0).length === 1 ? 0 : ecart;
  return positives.map(nombre => {
    const longueurBrute = total ? nombre / total * circonference : 0;
    const arc = { longueur: Math.max(0, longueurBrute - ecartEffectif), offset: -offset, circonference };
    offset += longueurBrute;
    return arc;
  });
}

/** Retourne la valeur numérique finie, ou `undefined` si absente, nulle ou non finie. */
export function valeurPresente(donnee: Donnee, serie: Serie): number | undefined {
  const nombre = donnee.valeurs[serie.cle];
  return typeof nombre === 'number' && Number.isFinite(nombre) ? nombre : undefined;
}

/**
 * Pour les genres hors courbes (barres, flux, beignet, jauge), une valeur absente, nulle ou non finie vaut 0.
 * GraphAire et Sparkline emploient `valeurPresente` pour interrompre la courbe aux valeurs manquantes.
 */
export function valeur(donnee: Donnee, serie: Serie): number {
  return valeurPresente(donnee, serie) ?? 0;
}

/** Les valeurs négatives s'empilent sous zéro, indépendamment des positives. */
export function empile(donnees: readonly Donnee[], series: readonly Serie[]) {
  return donnees.map(donnee => {
    let positif = 0;
    let negatif = 0;
    return series.map(serie => {
      const nombre = valeur(donnee, serie);
      const bas = nombre >= 0 ? positif : negatif;
      if (nombre >= 0) positif += nombre;
      else negatif += nombre;
      return { bas, haut: bas + nombre };
    });
  });
}

export function gantt(debut: number, fin: number, min: number, max: number, largeur: number) {
  const position = echelle(min, max, 0, largeur);
  const gauche = position(Math.max(min, Math.min(max, debut)));
  const droite = position(Math.max(min, Math.min(max, fin)));
  return { x: gauche, largeur: Math.max(0, droite - gauche) };
}

/** Teintes de projet des séries (`--teinte-<nom>`), dans l'ordre de la palette ; la septième série reboucle. */
export const TEINTES_SERIES = ['or', 'ciel', 'corail', 'sauge', 'lilas', 'ardoise'] as const;

/** Bornes d’un libellé ancré, relatives à son ancre, pour le CSS de `.rk-graph-etiquette-ancre`. */
export function bornesEtiquette(etiquette: Etiquette): Record<string, string> {
  if (!etiquette.limites) return {};
  const [gauche, droite] = etiquette.limites;
  return { '--rk-ancre-gauche': `${gauche - etiquette.x}px`, '--rk-ancre-droite': `${droite - etiquette.x}px` };
}

const JETON_CSS = /^var\(--[a-zA-Z0-9-]+\)$/;

export function couleur(serie: Serie | undefined, index: number): string {
  return serie?.couleur && JETON_CSS.test(serie.couleur)
    ? serie.couleur
    : `var(--teinte-${TEINTES_SERIES[index % TEINTES_SERIES.length]})`;
}

/** Couleur d’une catégorie (beignet) : `donnee.couleur` si jeton valide, sinon `series[index]`, sinon palette. */
export function couleurCategorie(props: GraphProps, index: number): string {
  const teinte = props.donnees[index]?.couleur;
  if (teinte && JETON_CSS.test(teinte)) return teinte;
  return couleur(props.series[index], index);
}

export function dateValide(timestamp: unknown): timestamp is number {
  return typeof timestamp === 'number' && Number.isFinite(new Date(timestamp).getTime());
}

const formatDate = new Intl.DateTimeFormat('fr-FR', { day: 'numeric', month: 'short', timeZone: 'UTC' });
export function dateCourte(timestamp: number): string {
  return dateValide(timestamp) ? formatDate.format(timestamp) : `Date invalide (${String(timestamp)})`;
}

const JOUR = 86400000;
/** Au plus huit repères, en jours/semaines/mois selon l’étendue. Boucle bornée même sur 200 000 ans. */
export function graduationsGantt(min: number, max: number, largeur?: number): number[] {
  if (!dateValide(min) || !dateValide(max) || max <= min) return [];
  const jours = (max - min) / JOUR;
  const resultat: number[] = [];
  if (jours <= 49) {
    const pas = jours <= 7 ? Math.max(1, Math.ceil(jours / 6)) : jours <= 14 ? 2 : 7;
    for (let index = 0; index < 8; index++) {
      const date = min + index * pas * JOUR;
      if (date > max) break;
      resultat.push(date);
    }
  } else {
    const debut = new Date(min);
    const fin = new Date(max);
    const mois = Math.max(1, (fin.getUTCFullYear() - debut.getUTCFullYear()) * 12 + fin.getUTCMonth() - debut.getUTCMonth());
    const pas = Math.max(1, Math.ceil(mois / 6));
    for (let index = 0; index < 8; index++) {
      const date = new Date(min);
      date.setUTCDate(1);
      date.setUTCMonth(debut.getUTCMonth() + index * pas);
      const timestamp = index === 0 ? min : date.getTime();
      if (!dateValide(timestamp) || timestamp > max) break;
      if (timestamp >= min) resultat.push(timestamp);
    }
  }
  if (largeur === undefined || !Number.isFinite(largeur) || largeur <= 0 || resultat.length <= 1) {
    return resultat;
  }
  const position = echelle(min, max, 12, largeur - 12);
  const etiquettes = resultat.map(date => ({ texte: dateCourte(date), x: position(date) }));
  return rangsSansChevauchement(etiquettes, largeur).map(index => resultat[index]!);
}

function ajouter(dessin: Dessin, tag: Forme['tag'], attrs: Forme['attrs'], texte?: string, ancre?: Point) {
  const forme: Forme = { tag, attrs };
  if (texte) forme.texte = texte;
  if (ancre) forme.ancre = ancre;
  dessin.formes.push(forme);
  return forme;
}

/** Un chemin d’arc par part : le hit-test ne couvre pas les autres parts du cercle. */
function cheminArc(centre: Point, rayon: number, debut: number, longueur: number): string {
  const point = (angle: number) => ({ x: centre.x + Math.cos(angle) * rayon, y: centre.y + Math.sin(angle) * rayon });
  const depart = point(debut);
  if (longueur >= 2 * Math.PI - 1e-8) {
    const milieu = point(debut + Math.PI);
    return `M${depart.x},${depart.y}A${rayon},${rayon} 0 1 1 ${milieu.x},${milieu.y}A${rayon},${rayon} 0 1 1 ${depart.x},${depart.y}`;
  }
  const fin = point(debut + longueur);
  return `M${depart.x},${depart.y}A${rayon},${rayon} 0 ${longueur > Math.PI ? 1 : 0} 1 ${fin.x},${fin.y}`;
}

function dessinerBeignet(dessin: Dessin, props: GraphProps) {
  const serie = props.series[0];
  if (!serie) return;
  const rayon = Math.max(1, dessin.h / 2 - 12);
  const centre = { x: dessin.w / 2, y: dessin.h / 2 };
  ajouter(dessin, 'circle', { cx: centre.x, cy: centre.y, r: rayon, fill: 'none', stroke: 'var(--bord)', 'stroke-width': 10 });
  arcs(props.donnees.map(donnee => valeur(donnee, serie)), rayon).forEach((segment, index) => {
    if (segment.longueur <= 0) return;
    const debut = -segment.offset / rayon - Math.PI / 2;
    const angle = segment.longueur / rayon;
    const milieu = debut + angle / 2;
    const ancre = { x: centre.x + Math.cos(milieu) * rayon, y: centre.y + Math.sin(milieu) * rayon };
    ajouter(dessin, 'path', {
      d: cheminArc(centre, rayon, debut, angle),
      fill: 'none',
      stroke: couleurCategorie(props, index),
      'stroke-width': 10,
      'pointer-events': 'visibleStroke',
    }, `${props.donnees[index]!.nom} : ${(props.formatValeur ?? String)(valeur(props.donnees[index]!, serie))}`, ancre);
  });
}

function dessinerGantt(dessin: Dessin, props: GraphProps) {
  const textes = textesGraphique(props.textes);
  const dates = props.donnees.flatMap(donnee => [donnee.debut, donnee.fin]).filter(dateValide);
  if (!dates.length) {
    // Une période entièrement invalide ne doit pas faire disparaître les tâches.
    props.donnees.forEach((donnee, index) => {
      const y = 32 + (index + .5) * 36;
      dessin.etiquettes.push({ texte: donnee.nom, x: -8, y, alignement: 'droite' });
      dessin.etiquettes.push({ texte: textes.datesInvalides, x: 12, y, alignement: 'gauche' });
    });
    return;
  }
  const min = Math.min(...dates);
  const max = Math.min(8.64e15, Math.max(min + JOUR, ...dates));
  const position = echelle(min, max, 12, dessin.w - 12);
  const hauteurLigne = 36;
  const maintenant = props.aujourdHui;
  const xJour = dateValide(maintenant) && maintenant >= min && maintenant <= max ? position(maintenant) : undefined;
  const candidats = graduationsGantt(min, max)
    .map(date => ({ x: position(date), texte: dateCourte(date) }));
  const texteJourComplet = textes.aujourdhui;
  const paddingJour = 6;
  const margeEtiquettes = 4;
  // Une date peut mordre de 18 px sur la marge droite du dessin (32 px en CSS) : elle reste lisible à 390 px.
  const bordDroit = dessin.w + 18;
  const chevaucheJour = (x: number, texte: string, texteJour: string) => {
    if (xJour === undefined) return false;
    const demiLargeurJour = texteJour.length * LARGEUR_CARACTERE / 2 + paddingJour;
    const [gaucheDate, droiteDate] = empriseDateX(texte, x, bordDroit);
    return droiteDate + margeEtiquettes > xJour - demiLargeurJour
      && xJour + demiLargeurJour + margeEtiquettes > gaucheDate;
  };
  const sansObstacle = rangsSansChevauchement(candidats, bordDroit).map(index => candidats[index]!);
  const texteJour = sansObstacle.some(({ x, texte }) => chevaucheJour(x, texte, texteJourComplet))
    ? textes.aujourdhuiCourt : texteJourComplet;
  const libres = candidats.filter(({ x, texte }) => !chevaucheJour(x, texte, texteJour));
  const retenues = rangsSansChevauchement(libres, bordDroit).map(index => libres[index]!);
  retenues.forEach(({ x, texte }) => {
    ajouter(dessin, 'line', {
      x1: x, x2: x, y1: 32, y2: dessin.h, stroke: 'var(--bord-champ)', 'stroke-dasharray': '2 4',
    });
    dessin.etiquettes.push({ texte, x, y: 12, alignement: 'ancre', limites: [0, bordDroit] });
  });
  props.donnees.forEach((donnee, index) => {
    const debut = dateValide(donnee.debut) ? donnee.debut : min;
    const fin = dateValide(donnee.fin) ? donnee.fin : debut;
    const barre = gantt(debut, fin, min, max, dessin.w - 24);
    const indexSerie = Math.max(0, props.series.findIndex(serie => serie.cle === donnee.serie));
    const remplissage = couleur(props.series[indexSerie], indexSerie);
    const attributs = { x: barre.x + 12, y: 32 + index * hauteurLigne + 8, width: barre.largeur, height: 20, rx: 4, fill: remplissage };
    const texte = `${donnee.nom} : ${dateCourte(donnee.debut!)} – ${dateCourte(donnee.fin!)}`;
    const ancre = { x: attributs.x + attributs.width / 2, y: attributs.y };
    ajouter(dessin, 'rect', { ...attributs, opacity: .55 }, texte, ancre);
    const avancement = Number.isFinite(donnee.avancement) ? donnee.avancement! : 0;
    ajouter(dessin, 'rect', { ...attributs, width: barre.largeur * Math.max(0, Math.min(1, avancement)), 'pointer-events': 'none' });
    dessin.etiquettes.push({ texte: donnee.nom, x: -8, y: 32 + (index + .5) * hauteurLigne, alignement: 'droite', couleur: remplissage });
  });
  if (xJour !== undefined) {
    const x = xJour;
    ajouter(dessin, 'line', { x1: x, x2: x, y1: 26, y2: dessin.h, stroke: 'var(--accent-plein)' });
    dessin.etiquettes.push({ texte: texteJour, x, y: 12, classe: 'aujourdhui' });
  }
}

function dessinerJauge(dessin: Dessin, props: GraphProps) {
  const rayon = Math.max(1, Math.min(dessin.w / 2 - 12, dessin.h - 12));
  const centre = dessin.w / 2;
  const bas = dessin.h - 8;
  const chemin = `M${centre - rayon},${bas}A${rayon},${rayon} 0 0 1 ${centre + rayon},${bas}`;
  const attributs = { d: chemin, fill: 'none', 'stroke-width': 10, pathLength: 100 };
  ajouter(dessin, 'path', { ...attributs, stroke: 'var(--bord)' });
  const nombre = props.series[0] ? valeur(props.donnees[0]!, props.series[0]) : 0;
  const borne = Math.max(0, Math.min(100, nombre));
  const angle = Math.PI + borne / 100 * Math.PI;
  const ancre = { x: centre + Math.cos(angle) * rayon, y: bas + Math.sin(angle) * rayon };
  ajouter(dessin, 'path', {
    ...attributs,
    stroke: couleur(props.series[0], 0),
    'stroke-dasharray': `${borne} 100`,
  }, `${props.donnees[0]!.nom} : ${(props.formatValeur ?? String)(nombre)}`, ancre);
}

type CadreCartesien = {
  dessin: Dessin;
  props: GraphProps;
  genre: Genre;
  positionValeur: (nombre: number) => number;
  positionCategorie: (index: number) => number;
  pas: number;
  bornes: number[];
  /** Haut et bas du tracé en pixels, seulement quand l’axe Y a des bornes imposées. */
  limites?: readonly [number, number] | undefined;
};

/**
 * Bornes imposées : l’axe va de `minY` à `maxY` ; seules les graduations rondes comprises restent. De quatre à huit
 * intervalles, le premier pas qui tombe sur les deux bornes l’emporte, sinon le premier qui donne trois graduations.
 */
function bornesImposees(props: GraphProps, automatiques: readonly number[]) {
  const bas = Number.isFinite(props.minY) ? props.minY! : undefined;
  const haut = Number.isFinite(props.maxY) ? props.maxY! : undefined;
  if (bas === undefined && haut === undefined) return undefined;
  const minimum = bas ?? automatiques[0]!;
  const maximum = haut ?? automatiques.at(-1)!;
  if (!(maximum > minimum)) return undefined;
  const tolerance = (maximum - minimum) * 1e-9;
  const comprises = (nombre: number) => ticks(minimum, maximum, nombre)
    .filter(graduation => graduation >= minimum - tolerance && graduation <= maximum + tolerance);
  const candidats = [4, 5, 6, 7, 8].map(comprises);
  const exacts = candidats.find(liste => Math.abs(liste[0]! - minimum) <= tolerance
    && Math.abs(liste.at(-1)! - maximum) <= tolerance);
  const graduations = exacts ?? candidats.find(liste => liste.length >= 3) ?? candidats[0]!;
  return { minimum, maximum, graduations };
}

/** Abscisse d’un index de donnée sur une courbe ; un index décimal tombe entre deux points. */
function abscisseCourbe(nombre: number, largeur: number) {
  return (index: number) => nombre === 1 ? largeur / 2 : echelle(0, nombre - 1, 16, largeur - 16)(index);
}

/** Dessus du tracé : 16 px sans en-tête d’annotations. */
function creerCadre(dessin: Dessin, genre: Genre, props: GraphProps, haut = 16): CadreCartesien {
  const estCourbe = genre === 'aire' || genre === 'sparkline';
  const valeurs = estCourbe
    ? props.donnees.flatMap(donnee => props.series.flatMap(serie => {
      const nombre = valeurPresente(donnee, serie);
      return nombre === undefined ? [] : [nombre];
    }))
    : props.donnees.flatMap(donnee => props.series.map(serie => valeur(donnee, serie)));
  const piles = empile(props.donnees, props.series);
  const extremes = genre === 'flux' ? piles.flatMap(ligne => ligne.flatMap(segment => [segment.bas, segment.haut])) : valeurs;
  const min = Math.min(0, ...extremes);
  const max = Math.max(0, ...extremes);
  const automatiques = ticks(min, max);
  const imposees = genre === 'aire' ? bornesImposees(props, automatiques) : undefined;
  const bornes = imposees?.graduations ?? automatiques;
  dessin.ticks = bornes;
  let minimum = imposees?.minimum ?? bornes[0]!;
  let maximum = imposees?.maximum ?? bornes.at(-1)!;
  let sparklineBornee = false;
  if (genre === 'sparkline' && valeurs.length) {
    const bas = Math.min(...valeurs);
    const hautVal = Math.max(...valeurs);
    const marge = (hautVal - bas) * .15 || Math.abs(bas) * .05 || .1;
    const autoMin = bas - marge;
    const autoMax = hautVal + marge;
    const basImpose = Number.isFinite(props.minY) ? props.minY! : undefined;
    const hautImpose = Number.isFinite(props.maxY) ? props.maxY! : undefined;
    if (basImpose !== undefined || hautImpose !== undefined) {
      const candMin = basImpose ?? autoMin;
      const candMax = hautImpose ?? autoMax;
      if (candMax > candMin) {
        minimum = candMin;
        maximum = candMax;
        sparklineBornee = true;
      } else {
        minimum = autoMin;
        maximum = autoMax;
      }
    } else {
      minimum = autoMin;
      maximum = autoMax;
    }
  }
  const horizontal = genre === 'horizontal';
  const hautTrace = genre === 'sparkline' ? 3 : haut;
  const basTrace = dessin.h - (genre === 'sparkline' ? 3 : 12);
  const projection = horizontal
    ? echelle(minimum, maximum, 12, dessin.w - 12)
    : echelle(minimum, maximum, basTrace, hautTrace);
  // Hors bornes, une valeur est écrêtée au bord de l’axe : le tracé reste continu.
  const ecrete = Boolean(imposees) || sparklineBornee;
  const positionValeur = ecrete
    ? (nombre: number) => projection(Math.max(minimum, Math.min(maximum, nombre)))
    : projection;
  const limites = ecrete ? [hautTrace, basTrace] as const : undefined;
  const pas = (horizontal ? dessin.h : dessin.w - 24) / props.donnees.length;
  const courbe = abscisseCourbe(props.donnees.length, dessin.w);
  const positionCategorie = (index: number) => {
    if (genre === 'aire' || genre === 'sparkline') return courbe(index);
    return 12 + (index + .5) * pas;
  };
  return { dessin, props, genre, positionValeur, positionCategorie, pas, bornes, limites };
}

function dessinerAxes(cadre: CadreCartesien) {
  const { dessin, props, genre, positionValeur, positionCategorie, bornes, pas } = cadre;
  if (genre === 'sparkline') return;
  // Le flux catégoriel n’a pas d’axe Y ; les hauteurs sont comparables sans petites graduations serrées.
  if (genre !== 'flux') {
    const horizontal = genre === 'horizontal';
    let maxCaracteresY = 0;
    const graduationsX: { texte: string; x: number }[] = [];
    bornes.forEach(nombre => {
      const coordonnee = positionValeur(nombre);
      const texte = (props.formatValeur ?? String)(nombre);
      if (!horizontal) maxCaracteresY = Math.max(maxCaracteresY, texte.length);
      ajouter(dessin, 'line', horizontal
        ? {
          x1: coordonnee, x2: coordonnee, y1: 0, y2: dessin.h,
          stroke: 'var(--bord-champ)', 'stroke-dasharray': '2 4',
        }
        : {
          x1: 12, x2: dessin.w - 12, y1: coordonnee, y2: coordonnee,
          stroke: 'var(--bord-champ)', 'stroke-dasharray': '2 4',
        });
      if (horizontal) {
        graduationsX.push({ texte, x: coordonnee });
      } else {
        dessin.etiquettes.push({ texte, x: -10, y: coordonnee, alignement: 'droite', classe: 'axe-y' });
      }
    });
    if (horizontal) {
      for (const index of rangsSansChevauchement(graduationsX, dessin.w)) {
        const { texte, x } = graduationsX[index]!;
        dessin.etiquettes.push({ texte, x, y: dessin.h + 16, alignement: 'ancre', limites: [0, dessin.w] });
      }
    }
    if (genre === 'aire' || genre === 'barres') {
      dessin.margeGauche = Math.min(120, Math.max(52, maxCaracteresY * LARGEUR_CARACTERE + 14));
    }
  }
  if (genre === 'horizontal') {
    let maxCaracteresNom = 0;
    props.donnees.forEach((donnee, index) => {
      maxCaracteresNom = Math.max(maxCaracteresNom, donnee.nom.length);
      dessin.etiquettes.push({
        texte: donnee.nom, x: -12, y: (index + .5) * pas, alignement: 'droite', classe: 'axe-y',
      });
    });
    dessin.margeGauche = Math.min(160, Math.max(52, maxCaracteresNom * LARGEUR_CARACTERE + 16));
    return;
  }
  for (const index of rangsDatesX(cadre)) {
    dessin.etiquettes.push({
      texte: props.donnees[index]!.nom,
      x: positionCategorie(index),
      y: dessin.h + 18,
      alignement: 'ancre',
      limites: [0, dessin.w],
    });
  }
}

// Dates de l’axe X et du Gantt, en 12 px : 7 px par caractère au plus, 8 px au moins entre deux dates.
const ECART_DATES_X = 8;

/** Bornes horizontales estimées d’une date après serrage dans `[0, w]`. */
function empriseDateX(texte: string, x: number, largeurDessin: number): readonly [number, number] {
  const largeur = texte.length * LARGEUR_CARACTERE;
  const gauche = Math.max(0, Math.min(x - largeur / 2, largeurDessin - largeur));
  return [gauche, gauche + largeur];
}

/** Vrai si deux libellés se touchent sur l’axe, serrage aux bords compris. */
function chevauchentX(
  a: { texte: string; x: number },
  b: { texte: string; x: number },
  largeurDessin: number,
): boolean {
  const [gaucheA, droiteA] = empriseDateX(a.texte, a.x, largeurDessin);
  const [gaucheB, droiteB] = empriseDateX(b.texte, b.x, largeurDessin);
  return droiteA + ECART_DATES_X > gaucheB && droiteB + ECART_DATES_X > gaucheA;
}

/**
 * Le plus de dates que la largeur permet, sans chevauchement, de la première à la dernière. Les rangs sont répartis
 * à pas constant, arrondi : deux intervalles diffèrent d’un rang au plus. Sans place pour deux dates, la première
 * reste seule.
 */
function rangsSansChevauchement(
  etiquettes: readonly { texte: string; x: number }[],
  largeurDessin: number,
): number[] {
  if (etiquettes.length <= 1) return etiquettes.map((_, index) => index);
  const dernier = etiquettes.length - 1;
  for (let nombre = etiquettes.length; nombre >= 2; nombre--) {
    const rangs = Array.from({ length: nombre }, (_, rang) => Math.round(rang * dernier / (nombre - 1)));
    const valide = rangs.every((index, rang) =>
      rang === 0 || !chevauchentX(etiquettes[rangs[rang - 1]!]!, etiquettes[index]!, largeurDessin));
    if (valide) return rangs;
  }
  return [0];
}

function rangsDatesX(cadre: CadreCartesien): number[] {
  const etiquettes = cadre.props.donnees.map((donnee, index) => ({
    texte: donnee.nom,
    x: cadre.positionCategorie(index),
  }));
  return rangsSansChevauchement(etiquettes, cadre.dessin.w);
}

function dessinerCourbes(cadre: CadreCartesien) {
  const { dessin, props, genre, positionValeur, positionCategorie, limites } = cadre;
  props.series.forEach((serie, indexSerie) => {
    const teinte = couleur(serie, indexSerie);
    const segments: { point: Point; index: number }[][] = [];
    let courant: { point: Point; index: number }[] = [];
    props.donnees.forEach((donnee, index) => {
      const nombre = valeurPresente(donnee, serie);
      if (nombre === undefined) {
        if (courant.length) {
          segments.push(courant);
          courant = [];
        }
        return;
      }
      courant.push({ point: { x: positionCategorie(index), y: positionValeur(nombre) }, index });
    });
    if (courant.length) segments.push(courant);
    const base = genre === 'sparkline' ? dessin.h : positionValeur(0);
    const epaisseur = Number.isFinite(serie.epaisseur) && serie.epaisseur! > 0 ? serie.epaisseur! : 2;
    for (const segment of segments) {
      if (segment.length > 1) {
        const points = segment.map(item => item.point);
        if (serie.aire !== false) {
          ajouter(dessin, 'path', { d: aire(points, base, limites), fill: teinte }).degrade = indexSerie;
        }
        ajouter(dessin, 'path', { d: lisse(points, limites), fill: 'none', stroke: teinte, 'stroke-width': epaisseur });
      }
    }
    for (const segment of segments) {
      const isole = segment.length === 1;
      for (const { point, index } of segment) {
        ajouter(dessin, 'circle', {
          cx: point.x, cy: point.y, r: 3, fill: teinte, 'data-singleton': isole ? 'true' : 'false',
        }, description(props, index, serie), { x: point.x, y: point.y });
      }
    }
  });
}

/**
 * Écarte les étiquettes de valeur des barres qui chevaucheraient une étiquette déjà gardée.
 * Parcourt les étiquettes dans l’ordre de position (`x` en vertical, `y` en horizontal) : une étiquette
 * est cachée si elle entre en collision (largeur estimée 7 px/caractère + 4 px d’écart en vertical ;
 * hauteur 14 px en horizontal), sauf si l’écart sur l’autre axe est d’au moins 14 px.
 * La valeur reste toujours dans l’infobulle et le nom accessible de la barre.
 */
function filtrerEtiquettesBarres(
  etiquettes: readonly Etiquette[],
  horizontal: boolean,
  largeurDessin: number,
): Etiquette[] {
  const triees = [...etiquettes].sort((a, b) => horizontal ? a.y - b.y : a.x - b.x);
  const gardees: Etiquette[] = [];
  const chevauchent = (a: Etiquette, b: Etiquette) => {
    if (horizontal) return Math.abs(b.x - a.x) < 14 && Math.abs(b.y - a.y) < 14;
    if (Math.abs(b.y - a.y) >= 14) return false;
    const [gaucheA, droiteA] = empriseDateX(a.texte, a.x, largeurDessin);
    const [gaucheB, droiteB] = empriseDateX(b.texte, b.x, largeurDessin);
    return droiteA + 4 > gaucheB && droiteB + 4 > gaucheA;
  };
  for (const etiquette of triees) {
    if (!gardees.some(existante => chevauchent(existante, etiquette))) gardees.push(etiquette);
  }
  return gardees;
}

function dessinerBarres(cadre: CadreCartesien) {
  const { dessin, props, genre, positionValeur, pas } = cadre;
  const horizontal = genre === 'horizontal';
  const etiquettesValeurs: Etiquette[] = [];
  props.series.forEach((serie, indexSerie) => {
    props.donnees.forEach((donnee, index) => {
      const nombre = valeur(donnee, serie);
      const depart = positionValeur(0);
      const arrivee = positionValeur(nombre);
      const bande = pas / (props.series.length + 1);
      const centreLigne = (index + .5) * pas + (indexSerie - (props.series.length - 1) / 2) * 14;
      const taille = Math.max(2, Math.abs(arrivee - depart));
      const attributs = horizontal
        ? { x: nombre < 0 ? depart - taille : depart, y: centreLigne - 5, width: taille, height: 10 }
        : {
          x: 12 + index * pas + indexSerie * bande + bande * .5,
          y: nombre < 0 ? depart : depart - taille,
          width: Math.max(1, bande - 4),
          height: taille,
        };
      const teinte = donnee.couleur ? couleur({ ...serie, couleur: donnee.couleur }, indexSerie) : couleur(serie, indexSerie);
      if (horizontal) ajouter(dessin, 'rect', { ...attributs, x: 12, width: dessin.w - 24, fill: 'var(--bord)', rx: 4 });
      const ancre = horizontal
        ? { x: nombre < 0 ? attributs.x : attributs.x + attributs.width, y: centreLigne }
        : { x: attributs.x + attributs.width / 2, y: nombre < 0 ? attributs.y + attributs.height : attributs.y };
      ajouter(dessin, 'rect', { ...attributs, rx: 4, fill: teinte }, description(props, index, serie), ancre);
      etiquettesValeurs.push(horizontal
        ? {
          texte: (props.formatValeur ?? String)(nombre),
          x: dessin.w + 8, y: centreLigne, alignement: 'gauche', classe: 'valeur',
        }
        : {
          texte: (props.formatValeur ?? String)(nombre),
          x: attributs.x + attributs.width / 2,
          y: nombre < 0 ? arrivee + 8 : arrivee - 8,
          alignement: 'ancre',
          limites: [0, dessin.w],
        });
    });
  });
  dessin.etiquettes.push(...filtrerEtiquettesBarres(etiquettesValeurs, horizontal, dessin.w));
}

function dessinerFlux(cadre: CadreCartesien) {
  const { dessin, props, pas, positionValeur } = cadre;
  const piles = empile(props.donnees, props.series);
  props.donnees.forEach((donnee, index) => {
    props.series.forEach((serie, indexSerie) => {
      const nombre = valeur(donnee, serie);
      if (nombre === 0) return;
      const segment = piles[index]![indexSerie]!;
      const depart = positionValeur(segment.bas);
      const arrivee = positionValeur(segment.haut);
      const unites = Number.isInteger(nombre) && Math.abs(nombre) <= 100 ? Math.abs(nombre) : 1;
      const hauteur = Math.abs(arrivee - depart) / unites;
      for (let unite = 0; unite < unites; unite++) {
        const x = 12 + index * pas + pas * .2;
        const y = Math.min(depart, arrivee) + unite * hauteur + 1;
        const largeurSegment = pas * .6;
        const forme = ajouter(dessin, 'rect', {
          x, y, width: largeurSegment, height: Math.max(1, hauteur - 2), rx: 2, fill: couleur(serie, indexSerie),
        }, description(props, index, serie), { x: x + largeurSegment / 2, y });
        forme.categorie = index;
      }
    });
  });
}

// Libellés d’annotation de 12 px : 7 px par caractère, 4 px entre deux libellés, une ligne d’en-tête de 18 px.
const LARGEUR_CARACTERE = 7;
const LIGNE_ENTETE = 18;
type Cellule = { centre: number; gauche: number; droite: number; texte: string };
type PeriodeVisible = { gauche: number; droite: number; libelle?: string; texte?: string };
/** `haut` : départ de la ligne, sous la ligne d’en-tête de son libellé. */
type RepereVisible = { x: number; haut: number; libelle: string; texte: string };
type Annotations = { haut: number; periodes: PeriodeVisible[]; reperes: RepereVisible[]; etiquettes: Etiquette[] };

function indexX(donnees: readonly Donnee[], position: PositionX): number | undefined {
  if (typeof position === 'string') {
    const index = donnees.findIndex(donnee => donnee.nom === position);
    return index < 0 ? undefined : index;
  }
  return Number.isFinite(position) ? position : undefined;
}

function nomX(donnees: readonly Donnee[], index: number, textes: TextesGraphique): string {
  const nom = (rang: number) => donnees[Math.max(0, Math.min(donnees.length - 1, rang))]!.nom;
  return Number.isInteger(index) ? nom(index) : textes.entre(nom(Math.floor(index)), nom(Math.ceil(index)));
}

function abreger(texte: string, largeur: number): string {
  const caracteres = Math.floor(largeur / LARGEUR_CARACTERE);
  if (texte.length <= caracteres) return texte;
  return caracteres >= 2 ? `${texte.slice(0, caracteres - 1).trimEnd()}…` : '';
}

/** Chaque élément reçoit la moitié de l’écart avec ses voisins : cellules et libellés ne se recouvrent pas. */
function cellules(elements: readonly Cellule[]): Cellule[] {
  const tries = [...elements].sort((a, b) => a.centre - b.centre);
  return tries.map((element, index) => {
    const precedent = tries[index - 1];
    const suivant = tries[index + 1];
    return {
      ...element,
      gauche: precedent ? Math.max(element.gauche, (precedent.centre + element.centre) / 2) : element.gauche,
      droite: suivant ? Math.min(element.droite, (element.centre + suivant.centre) / 2) : element.droite,
    };
  });
}

/**
 * Ancre chaque libellé sur son repère, dans sa cellule. Le navigateur le centre et ne le décale qu’au bord de la
 * cellule, sur sa vraie largeur ; l’estimation ne sert qu’à décider de l’abréviation.
 */
function placerLibelles(liste: readonly Cellule[], y: number, classe: string) {
  const etiquettes: Etiquette[] = [];
  let abrege = false;
  for (const { centre, gauche, droite, texte } of liste) {
    const court = abreger(texte, droite - gauche - 4);
    if (court !== texte) abrege = true;
    if (!court) continue;
    etiquettes.push({ texte: court, x: centre, y, alignement: 'ancre', classe, limites: [gauche + 2, droite - 2] });
  }
  return { etiquettes, abrege };
}

/** Une période couvre ses données de début et de fin, à un demi-pas de part et d’autre, coupée au bord du graphe. */
function periodesVisibles(props: GraphProps, largeur: number): PeriodeVisible[] {
  const textes = textesGraphique(props.textes);
  const nombre = props.donnees.length;
  const abscisse = abscisseCourbe(nombre, largeur);
  const demiPas = nombre > 1 ? (largeur - 32) / (nombre - 1) / 2 : (largeur - 24) / 2;
  return (props.periodes ?? []).flatMap(periode => {
    const a = indexX(props.donnees, periode.debut);
    const b = indexX(props.donnees, periode.fin);
    if (a === undefined || b === undefined) return [];
    const debut = Math.max(0, Math.min(a, b));
    const fin = Math.min(nombre - 1, Math.max(a, b));
    if (debut > fin) return [];
    const gauche = Math.max(12, abscisse(debut) - demiPas);
    const droite = Math.min(largeur - 12, abscisse(fin) + demiPas);
    if (droite <= gauche) return [];
    const libelle = periode.libelle?.trim();
    if (!libelle) return [{ gauche, droite }];
    const nomDebut = nomX(props.donnees, debut, textes);
    const etendue = debut === fin ? nomDebut : `${nomDebut} – ${nomX(props.donnees, fin, textes)}`;
    return [{ gauche, droite, libelle, texte: textes.periode(etendue, libelle) }];
  });
}

/** Les repères hors de l’axe sont ignorés ; les autres sont triés de gauche à droite. */
function reperesVisibles(props: GraphProps, largeur: number): RepereVisible[] {
  const textes = textesGraphique(props.textes);
  const nombre = props.donnees.length;
  const abscisse = abscisseCourbe(nombre, largeur);
  return (props.reperes ?? []).flatMap(repere => {
    const index = indexX(props.donnees, repere.position);
    if (index === undefined || index < 0 || index > nombre - 1) return [];
    const libelle = (repere.libelle ?? '').trim();
    const nom = nomX(props.donnees, index, textes);
    return [{ x: abscisse(index), haut: 16, libelle, texte: textes.repere(nom, libelle) }];
  }).sort((a, b) => a.x - b.x);
}

/**
 * Une ligne d’en-tête si les libellés y tiennent entiers, sinon deux en alternance. Sur la seconde, un libellé
 * s’arrête aux lignes des repères voisins, qui la traversent ; ensuite seulement il s’abrège.
 */
function placerReperes(reperes: RepereVisible[], largeur: number, premiere: number): Etiquette[][] {
  const element = (repere: RepereVisible) => ({ centre: repere.x, gauche: 0, droite: largeur, texte: repere.libelle });
  const y = (rang: number) => (premiere + rang + .5) * LIGNE_ENTETE;
  // Le trait monte jusqu’au filet sous son libellé (bas de la ligne d’en-tête) et le recouvre d’un pixel.
  const pied = (rang: number) => y(rang) + LIGNE_ENTETE / 2 - 1;
  const seule = placerLibelles(cellules(reperes.map(element)), y(0), 'evenement');
  if (!seule.abrege || reperes.length < 2) {
    reperes.forEach(repere => repere.haut = pied(0));
    return [seule.etiquettes];
  }
  const pairs = reperes.filter((_, index) => index % 2 === 0);
  const impairs = reperes.flatMap((repere, index) => index % 2 ? [{
    centre: repere.x,
    // Le filet s’arrête à 8 px des traits voisins : il ne paraît pas les rejoindre.
    gauche: Math.max(0, reperes[index - 1]!.x + 6),
    droite: Math.min(largeur, (reperes[index + 1]?.x ?? largeur + 6) - 6),
    texte: repere.libelle,
  }] : []);
  reperes.forEach((repere, index) => repere.haut = pied(index % 2));
  return [
    placerLibelles(cellules(pairs.map(element)), y(0), 'evenement').etiquettes,
    placerLibelles(impairs, y(1), 'evenement').etiquettes,
  ];
}

/** Les libellés d’annotation vivent dans un en-tête au-dessus du tracé : ils ne recouvrent jamais l’aire. */
function annoter(dessin: Dessin, props: GraphProps): Annotations {
  const periodes = periodesVisibles(props, dessin.w);
  const reperes = reperesVisibles(props, dessin.w);
  const lignes: Etiquette[][] = [];
  // Le libellé d’une bande se centre sur elle et peut la déborder, jusqu’à mi-chemin de la bande voisine.
  const titrees = periodes.flatMap(({ gauche, droite, libelle }) => libelle
    ? [{ centre: (gauche + droite) / 2, gauche: 0, droite: dessin.w, texte: libelle }] : []);
  if (titrees.length) lignes.push(placerLibelles(cellules(titrees), LIGNE_ENTETE / 2, 'periode').etiquettes);
  if (reperes.some(repere => repere.libelle)) lignes.push(...placerReperes(reperes, dessin.w, lignes.length));
  const haut = lignes.length ? lignes.length * LIGNE_ENTETE + 8 : 16;
  // Un graphe trop bas garde son tracé : les libellés restent alors dans l’infobulle.
  if (dessin.h - 12 - haut < 48) {
    reperes.forEach(repere => repere.haut = 16);
    return { haut: 16, periodes, reperes, etiquettes: [] };
  }
  return { haut, periodes, reperes, etiquettes: lignes.flat() };
}

function dessinerPeriodes(dessin: Dessin, annotations: Annotations) {
  const { haut, periodes } = annotations;
  periodes.forEach(({ gauche, droite, texte }) => ajouter(dessin, 'rect', {
    x: gauche, y: haut, width: droite - gauche, height: Math.max(0, dessin.h - 12 - haut),
    fill: 'var(--surface-2)', 'data-annotation': 'periode',
  }, texte, texte ? { x: (gauche + droite) / 2, y: haut } : undefined));
}

/** Cible de survol et de focus, sous les points des séries pour ne pas leur voler le survol. */
function dessinerCiblesReperes(dessin: Dessin, annotations: Annotations) {
  const { haut, reperes } = annotations;
  reperes.forEach(({ x, haut: debutLigne, texte }) => ajouter(dessin, 'rect', {
    x: x - 6, y: haut, width: 12, height: Math.max(0, dessin.h - 12 - haut),
    fill: 'transparent', 'data-annotation': 'repere-cible',
  }, texte, { x, y: debutLigne }));
}

/** Ligne fine au-dessus de l’aire, de son libellé jusqu’à la base du tracé. */
function dessinerLignesReperes(dessin: Dessin, annotations: Annotations) {
  annotations.reperes.forEach(({ x, haut }) => ajouter(dessin, 'line', {
    x1: x, x2: x, y1: haut, y2: dessin.h - 12, stroke: 'var(--doux)', 'data-annotation': 'repere',
  }));
}

function dessinerCartesien(dessin: Dessin, genre: Genre, props: GraphProps) {
  const annotations = genre === 'aire' ? annoter(dessin, props) : undefined;
  const cadre = creerCadre(dessin, genre, props, annotations?.haut);
  if (annotations) {
    dessinerPeriodes(dessin, annotations);
    dessin.etiquettes.push(...annotations.etiquettes);
  }
  dessinerAxes(cadre);
  if (annotations) dessinerCiblesReperes(dessin, annotations);
  if (genre === 'aire' || genre === 'sparkline') dessinerCourbes(cadre);
  else if (genre === 'flux') dessinerFlux(cadre);
  else dessinerBarres(cadre);
  if (annotations) dessinerLignesReperes(dessin, annotations);
}

function description(props: GraphProps, index: number, serie: Serie): string {
  const donnee = props.donnees[index]!;
  return `${donnee.nom}, ${serie.nom} : ${(props.formatValeur ?? String)(valeur(donnee, serie))}`;
}

function hauteurParDefaut(genre: Genre, lignes: number): number {
  if (genre === 'sparkline') return 36;
  if (genre === 'flux') return 160;
  if (genre === 'gantt') return 32 + lignes * 36;
  return 200;
}

export function geometrie(genre: Genre, props: GraphProps, largeur: number): Dessin {
  const dessin: Dessin = {
    formes: [],
    etiquettes: [],
    w: Number.isFinite(largeur) ? Math.max(48, largeur) : 300,
    h: Number.isFinite(props.hauteur) ? Math.max(36, props.hauteur!) : hauteurParDefaut(genre, props.donnees.length),
    ticks: [],
  };
  if (genre === 'beignet') dessin.w = dessin.h = Math.min(dessin.w, dessin.h);
  if (genre === 'gantt') dessin.h = Math.max(dessin.h, 32 + props.donnees.length * 36);
  if (!props.donnees.length || !props.series.length) {
    dessin.h = 36;
    return dessin;
  }
  if (genre === 'beignet') dessinerBeignet(dessin, props);
  else if (genre === 'gantt') dessinerGantt(dessin, props);
  else if (genre === 'jauge') dessinerJauge(dessin, props);
  else dessinerCartesien(dessin, genre, props);
  return dessin;
}
