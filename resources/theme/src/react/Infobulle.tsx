import { cloneElement, useEffect, useId, useRef, useState, type CSSProperties, type FocusEvent, type KeyboardEvent as EvtClavier, type ReactElement } from 'react';
import { largeurBulle, limitesHorizontales } from '../charte/infobulle';
import { classes, type PositionInfobulle } from './types';

export interface InfobulleProps {
  texte: string;
  position?: PositionInfobulle | undefined;
  /** Le déclencheur : un seul élément, qui reçoit `aria-describedby`. */
  children: ReactElement<{ 'aria-describedby'?: string | undefined }>;
}

const DELAI = 300;
const MARGE = 8;
const ECART = 8;

/**
 * Infobulle autour de son déclencheur : affichée au survol après 300 ms et au focus, masquée à Échap et à la sortie, et survolable (WCAG 1.4.13).
 * Jamais pour une information indispensable : elle n'existe pas au toucher.
 */
export function Infobulle({ texte, position = 'haut', children }: InfobulleProps) {
  const [visible, setVisible] = useState(false);
  const [recalage, setRecalage] = useState<{ position: PositionInfobulle; decalage: number } | null>(null);
  const zone = useRef<HTMLSpanElement>(null);
  const bulle = useRef<HTMLSpanElement>(null);
  const minuterie = useRef<ReturnType<typeof setTimeout> | undefined>(undefined);
  const idBulle = `infobulle-${useId().replaceAll(':', '')}`;

  /** Recale la bulle dans la fenêtre et dans le conteneur qui défile ou rogne : décalage horizontal pour `haut` et `bas`, bascule sur `haut` si `gauche` ou `droite` manquent de place,
   *  puis bascule de `haut` à `bas` (et inversement) si la place manque de ce côté de la fenêtre et suffit de l'autre. */
  const afficher = (): void => {
    const z = zone.current?.getBoundingClientRect();
    const largeur = bulle.current ? largeurBulle(bulle.current) : undefined;
    if (z && largeur !== undefined && zone.current) {
      const limites = limitesHorizontales(zone.current);
      let cote = position;
      if (cote === 'gauche' && z.left - ECART - largeur < limites.gauche + MARGE) cote = 'haut';
      else if (cote === 'droite' && z.right + ECART + largeur > limites.droite - MARGE) cote = 'haut';
      if (cote === 'haut' || cote === 'bas') {
        const hauteur = bulle.current ? bulle.current.offsetHeight || bulle.current.getBoundingClientRect().height : 0;
        const placeHaut = z.top - ECART - hauteur >= MARGE;
        const placeBas = z.bottom + ECART + hauteur <= window.innerHeight - MARGE;
        if (cote === 'haut' && !placeHaut && placeBas) cote = 'bas';
        else if (cote === 'bas' && !placeBas && placeHaut) cote = 'haut';
      }
      let delta = 0;
      if (cote === 'haut' || cote === 'bas') {
        const gauche = z.left + z.width / 2 - largeur / 2;
        if (gauche < limites.gauche + MARGE) delta = limites.gauche + MARGE - gauche;
        else if (gauche + largeur > limites.droite - MARGE) delta = limites.droite - MARGE - (gauche + largeur);
      }
      setRecalage({ position: cote, decalage: delta });
    }
    setVisible(true);
  };

  const annuler = (): void => {
    clearTimeout(minuterie.current);
    minuterie.current = undefined;
  };
  const masquer = (): void => {
    annuler();
    setVisible(false);
  };
  useEffect(() => annuler, []);

  const existant = children.props['aria-describedby'];
  return (
    <span
      ref={zone}
      className="rk-infobulle-zone rk-infobulle-pilotee"
      onMouseEnter={() => {
        annuler();
        minuterie.current = setTimeout(afficher, DELAI);
      }}
      onMouseLeave={masquer}
      onFocus={() => {
        annuler();
        afficher();
      }}
      onBlur={(e: FocusEvent) => {
        if (!(e.relatedTarget instanceof Node && zone.current?.contains(e.relatedTarget))) masquer();
      }}
      onKeyDown={(e: EvtClavier) => {
        if (e.key === 'Escape') masquer();
      }}
    >
      {cloneElement(children, { 'aria-describedby': existant ? `${existant} ${idBulle}` : idBulle })}
      <span
        ref={bulle}
        id={idBulle}
        role="tooltip"
        className={classes('rk-infobulle', `rk-infobulle-${recalage?.position ?? position}`, visible && 'rk-infobulle-visible')}
        style={{ '--rk-infobulle-decalage': `${String(recalage?.decalage ?? 0)}px` } as CSSProperties}
      >
        {texte}
      </span>
    </span>
  );
}
