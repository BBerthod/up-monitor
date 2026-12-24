import { useEffect, useLayoutEffect, useId, useRef } from 'react';
import { suivreParcours } from '../charte/suivre-parcours';

export interface BulleParcoursProps {
  anneau?: boolean;
  ouvert: boolean;
  cible: HTMLElement | null;
  titre: string;
  texte: string;
  etape: number;
  total: number;
  onPrecedent: () => void;
  onSuivant: () => void;
  onFermer: () => void;
}

const useAvantPeinture = typeof window === 'undefined' ? useEffect : useLayoutEffect;

export function BulleParcours(props: BulleParcoursProps) {
  const {
    ouvert,
    cible,
    titre,
    texte,
    etape,
    total,
    onPrecedent,
    onSuivant,
    anneau = true,
  } = props;
  const ref = useRef<HTMLDivElement>(null);
  const refAnneau = useRef<HTMLDivElement>(null);
  const dernieresProps = useRef(props);
  dernieresProps.current = props;
  const suivi = useRef<ReturnType<typeof suivreParcours> | null>(null);
  const id = `parcours-titre-${useId().replaceAll(':', '')}`;

  useAvantPeinture(() => {
    if (!ouvert || !ref.current) return;
    const controle = suivreParcours(ref.current, () => ({
      cible: dernieresProps.current.cible,
      anneau: refAnneau.current,
      etape: dernieresProps.current.etape,
      fermer: dernieresProps.current.onFermer,
    }));
    suivi.current = controle;
    return () => {
      controle.arreter();
      suivi.current = null;
    };
  }, [ouvert]);

  useAvantPeinture(() => {
    suivi.current?.actualiser();
  }, [cible, etape, titre, texte, anneau, total]);

  if (!ouvert) return null;
  return (
    <div className="rk-parcours-conteneur">
      {anneau && cible && (
        <div
          ref={refAnneau}
          className="rk-parcours-anneau"
          aria-hidden="true"
        />
      )}
      <div
        ref={ref}
        className="rk-parcours"
        role="dialog"
        aria-labelledby={id}
        tabIndex={-1}
      >
        <div className="rk-parcours-contenu">
          <div className="rk-parcours-progression">
            <span aria-hidden="true">
              {etape} sur {total}
            </span>
            <span
              className="rk-parcours-segments"
              aria-hidden="true"
            >
              {Array.from({ length: total }, (_, i) => (
                <i
                  key={i}
                  data-actif={i < etape}
                />
              ))}
            </span>
          </div>
          <p
            className="rk-sr"
            aria-live="polite"
            aria-atomic="true"
          >
            Étape {etape} sur {total} : {titre}
          </p>
          <h2 id={id}>{titre}</h2>
          <p>{texte}</p>
          <div className="rk-parcours-actions">
            <button
              type="button"
              className="rk-bouton"
              disabled={etape <= 1}
              onClick={onPrecedent}
            >
              Précédent
            </button>
            <button
              type="button"
              className="rk-bouton rk-bouton-primaire"
              onClick={onSuivant}
            >
              {etape >= total ? 'Terminer' : 'Suivant'}
            </button>
            <button
              type="button"
              className="rk-bouton rk-bouton-discret"
              onClick={props.onFermer}
            >
              Passer
            </button>
          </div>
        </div>
      </div>
    </div>
  );
}
