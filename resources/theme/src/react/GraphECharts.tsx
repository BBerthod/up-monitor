import type { EChartsOption } from 'echarts';
import { useEffect, useId, useRef } from 'react';
import { piloterGraphique, STYLE_MASQUE, styleDessin, type ElementGraphique, type FabriqueGraphique, type MiseAJourGraphique, type PiloteGraphique } from '../graphiques/enveloppe';

export interface GraphEChartsProps {
  /** Option déjà construite par une fabrique de `src/graphiques`. Un changement de thème recrée l'instance mais ne la reconstruit pas : préférer `fabrique`. */
  option?: EChartsOption | undefined;
  /** Rappelée avec la largeur mesurée du conteneur et à chaque changement de thème. Prime sur `option`. */
  fabrique?: FabriqueGraphique | undefined;
  /** Hauteur : pixels si nombre (280 par défaut), longueur CSS si chaîne. */
  hauteur?: number | string | undefined;
  /** Nom accessible du graphique. */
  libelle: string;
  description?: string | undefined;
  chargement?: boolean | undefined;
  /** `'remplacer'` (défaut) remplace l'option entière ; une liste fusionne en remplaçant ces composants (`replaceMerge`). */
  miseAJour?: MiseAJourGraphique | undefined;
  /** Clic sur un élément de série (part, barre, point). */
  onElement?: ((element: ElementGraphique) => void) | undefined;
  /** Clic dans la grille d'un axe de catégories : index de la catégorie. */
  onCategorie?: ((index: number) => void) | undefined;
}

/**
 * Enveloppe ECharts : charge ECharts à la demande, crée l'instance une fois le conteneur mesuré, suit la taille du
 * conteneur et le thème, détruit tout au démontage.
 */
export function GraphECharts({ option, fabrique, hauteur = 280, libelle, description, chargement = false, miseAJour = 'remplacer', onElement, onCategorie }: GraphEChartsProps) {
  const cible = useRef<HTMLDivElement>(null);
  const pilote = useRef<PiloteGraphique | null>(null);
  const idDescription = `graph-${useId().replaceAll(':', '')}`;
  // Les dernières valeurs, lues par le pilote sans le recréer.
  const courant = useRef({ option, fabrique, chargement, miseAJour, onElement, onCategorie });
  courant.current = { option, fabrique, chargement, miseAJour, onElement, onCategorie };

  useEffect(() => {
    const el = cible.current;
    if (el === null) return;
    const p = piloterGraphique(el, {
      option: () => courant.current.option,
      fabrique: () => courant.current.fabrique,
      chargement: () => courant.current.chargement,
      miseAJour: () => courant.current.miseAJour,
      surElement: (element) => courant.current.onElement?.(element),
      surCategorie: (index) => courant.current.onCategorie?.(index),
    });
    pilote.current = p;
    return () => {
      p.liberer();
      pilote.current = null;
    };
  }, []);

  useEffect(() => {
    pilote.current?.afficher();
  }, [option, fabrique, chargement]);

  const hauteurPrecedente = useRef(hauteur);
  useEffect(() => {
    if (hauteurPrecedente.current === hauteur) return;
    hauteurPrecedente.current = hauteur;
    pilote.current?.redimensionner();
  }, [hauteur]);

  return (
    <div className="rk-graph" role="img" aria-label={libelle} aria-describedby={description !== undefined ? idDescription : undefined} aria-busy={chargement} data-graphique="">
      <div ref={cible} aria-hidden="true" style={styleDessin(hauteur)} />
      {description !== undefined && (
        <span id={idDescription} style={STYLE_MASQUE}>
          {description}
        </span>
      )}
    </div>
  );
}
