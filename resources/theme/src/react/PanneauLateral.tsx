import { useId, type ReactNode } from 'react';
import { useDialogueNatif } from './dialogue-natif';
import { Pictogramme } from './Pictogramme';
import { classes, type CotePanneauLateral, type LargeurPanneauLateral, type OrigineFermetureModale } from './types';

export interface PanneauLateralProps {
  /** Contrôlé : le panneau suit cette valeur. */
  ouvert: boolean;
  /** Appelée avec `false` quand l'utilisateur ferme (bouton, Échap, voile) ; le parent met `ouvert` à jour. */
  onOuvert: (ouvert: boolean) => void;
  titre: string;
  /** `moyenne` (480 px) par défaut, `etroite` (360 px). Sous 640 px, le panneau occupe tout l'écran. */
  largeur?: LargeurPanneauLateral | undefined;
  /** `droite` (défaut) ou `gauche` : bord où le panneau se colle et d'où il glisse. */
  cote?: CotePanneauLateral | undefined;
  /** En-tête personnalisé : remplace le contenu visuel du titre. `titre` reste obligatoire et nomme le panneau pour les lecteurs d'écran (titre masqué). */
  entete?: ReactNode;
  /** Vrai par défaut : le bouton, Échap et le clic sur le voile ferment. Faux : seul le code ferme. */
  fermable?: boolean | undefined;
  libelleFermer?: string | undefined;
  /** Consultée à chaque demande de fermeture de l'utilisateur, seulement si `fermable` est vrai ; `false` refuse. Une fermeture par le code ne la consulte pas. */
  avantFermeture?: ((origine: OrigineFermetureModale) => boolean) | undefined;
  /** Actions du pied, alignées à droite. */
  pied?: ReactNode;
  /** Corps du panneau. */
  children?: ReactNode;
}

/**
 * Tiroir sur l'élément natif `<dialog>` ouvert par `showModal()`, qui glisse depuis la droite (ou la gauche, `cote`) : piège de focus, Échap et couche supérieure viennent du navigateur.
 * Même gestion de fermeture que `Modale` (bouton, Échap, voile, `avantFermeture`) ; le focus revient à l'élément qui l'avait à l'ouverture.
 */
export function PanneauLateral({ ouvert, onOuvert, titre, largeur = 'moyenne', cote = 'droite', entete, fermable = true, libelleFermer = 'Fermer', avantFermeture, pied, children }: PanneauLateralProps) {
  const { dialogue, demanderFermeture, gestionnaires } = useDialogueNatif({ ouvert, onOuvert, fermable, avantFermeture });
  const idTitre = `panneau-lateral-titre-${useId().replaceAll(':', '')}`;

  return (
    <dialog ref={dialogue} className={classes('rk-panneau-lateral', largeur !== 'moyenne' && `rk-panneau-lateral-${largeur}`, cote === 'gauche' && 'rk-panneau-lateral-gauche')} aria-labelledby={idTitre} {...gestionnaires}>
      <header className="rk-modale-entete">
        {entete !== undefined && entete !== null && entete !== false
          ? <><h2 id={idTitre} className="rk-sr">{titre}</h2><div className="rk-panneau-lateral-entete">{entete}</div></>
          : <h2 id={idTitre} className="rk-modale-titre">{titre}</h2>}
        {fermable && (
          <button type="button" className="rk-bouton-icone" aria-label={libelleFermer} onClick={() => demanderFermeture('bouton')}>
            <Pictogramme nom="fermer" />
          </button>
        )}
      </header>
      <div className="rk-modale-corps">{children}</div>
      {pied !== undefined && pied !== null && pied !== false && <footer className="rk-modale-pied">{pied}</footer>}
    </dialog>
  );
}
