import type { Dessin, GraphProps, Point } from './svg';
import { resume } from './presentation';

export type PlacementInfobulle = {
  position: 'dessus' | 'dessous';
  style: {
    left: string;
    top: string;
    '--rk-tip-gauche': string;
    '--rk-tip-droite': string;
  };
};

export function placementInfobulle(ancre: Point, largeur: number, _hauteur: number): PlacementInfobulle {
  const w = Number.isFinite(largeur) && largeur > 0 ? largeur : 1;
  const position = ancre.y < 40 ? 'dessous' : 'dessus';
  return {
    position,
    style: {
      left: `${ancre.x / w * 100}%`,
      top: `${ancre.y}px`,
      '--rk-tip-gauche': `${-ancre.x}px`,
      '--rk-tip-droite': `${w - ancre.x}px`,
    },
  };
}

export function ancreDateFlux(dessin: Dessin, index: number, nombre: number): Point {
  const segments = dessin.formes.filter(forme => forme.categorie === index && forme.ancre);
  if (segments.length) {
    return {
      x: segments[0]!.ancre!.x,
      y: Math.min(...segments.map(forme => forme.ancre!.y)),
    };
  }
  const pas = nombre ? (dessin.w - 24) / nombre : dessin.w;
  return { x: 12 + (index + .5) * pas, y: dessin.h - 12 };
}

export function indexClavier(touche: string, actif: number, nombre: number): number {
  if (!nombre) return 0;
  if (touche === 'Home') return 0;
  if (touche === 'End') return nombre - 1;
  if (touche === 'ArrowRight') return (actif + 1) % nombre;
  if (touche === 'ArrowLeft') return (actif + nombre - 1) % nombre;
  return actif;
}

export function descriptionDate(props: GraphProps, index: number): string {
  const donnee = props.donnees[index];
  return donnee ? resume({ ...props, donnees: [donnee] }) : '';
}

export function estVide(props: GraphProps): boolean {
  return props.donnees.length === 0 || props.series.length === 0;
}
