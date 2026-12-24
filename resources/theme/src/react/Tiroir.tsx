import { useId, type ReactNode } from 'react';
import { useDialogueNatif } from './dialogue-natif';
import type { OrigineFermetureModale } from './types';
import { Pictogramme } from './Pictogramme';

export interface TiroirProps {
  ouvert: boolean;
  onOuvert: (ouvert: boolean) => void;
  titre: ReactNode;
  enteteActions?: ReactNode;
  children?: ReactNode;
  pied?: ReactNode;
  fermable?: boolean;
  libelleFermer?: string;
  avantFermeture?: (origine: OrigineFermetureModale) => boolean;
}
/** Tiroir modal : le navigateur assure le piège de focus. */
export function Tiroir({
  ouvert,
  onOuvert,
  titre,
  enteteActions,
  children,
  pied,
  fermable = true,
  libelleFermer = 'Fermer',
  avantFermeture,
}: TiroirProps) {
  const { dialogue, demanderFermeture, gestionnaires } = useDialogueNatif({
    ouvert,
    onOuvert,
    fermable,
    avantFermeture,
  });
  const idTitre = `tiroir-titre-${useId().replaceAll(':', '')}`;
  return (
    <dialog
      ref={dialogue}
      className="rk-modale rk-tiroir"
      role="dialog"
      aria-modal="true"
      aria-labelledby={idTitre}
      {...gestionnaires}
    >
      <header className="rk-modale-entete">
        <h2
          id={idTitre}
          className="rk-modale-titre"
        >
          {titre}
        </h2>
        {enteteActions != null && enteteActions !== false && (
          <div className="rk-modale-entete-actions">{enteteActions}</div>
        )}
        {fermable && (
          <button
            type="button"
            className="rk-bouton-icone"
            aria-label={libelleFermer}
            onClick={() => demanderFermeture('bouton')}
          >
            <Pictogramme nom="fermer" />
          </button>
        )}
      </header>
      <div className="rk-modale-corps">{children}</div>
      {pied != null && pied !== false && <footer className="rk-modale-pied">{pied}</footer>}
    </dialog>
  );
}
