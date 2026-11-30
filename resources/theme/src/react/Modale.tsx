import { useEffect, useId, useRef, type ReactNode } from 'react';
import { suivreVoletOuvert } from '../charte/volet-modale';
import { useDialogueNatif } from './dialogue-natif';
import { Pictogramme } from './Pictogramme';
import { classes, type OrigineFermetureModale, type TailleModale } from './types';

export interface ModaleProps {
  /** Contrôlée : la modale suit cette valeur. */
  ouvert: boolean;
  /** Appelée avec `false` quand l'utilisateur ferme (bouton, Échap, voile) ; le parent met `ouvert` à jour. */
  onOuvert: (ouvert: boolean) => void;
  titre: ReactNode;
  surtitre?: ReactNode;
  description?: string | undefined;
  /** Fond plein par défaut, verre fort sur demande. */
  matiere?: 'pleine' | 'verre' | undefined;
  taille?: TailleModale | undefined;
  /** Vrai par défaut : le bouton, Échap et le clic sur le voile ferment. Faux : seul le code ferme. */
  fermable?: boolean | undefined;
  libelleFermer?: string | undefined;
  /**
   * Consultée à chaque demande de fermeture de l'utilisateur (Échap, voile, bouton), seulement si `fermable` est vrai.
   * Rendre `false` refuse : la modale reste ouverte et `onOuvert` n'est pas appelée. Une fermeture par le code ne la consulte pas.
   */
  avantFermeture?: ((origine: OrigineFermetureModale) => boolean) | undefined;
  /** Actions de l'en-tête, entre le titre et le bouton de fermeture. */
  enteteActions?: ReactNode;
  /** Corps de la modale. */
  children?: ReactNode;
  /** Actions du pied, alignées à droite. */
  pied?: ReactNode;
  /**
   * Volet d'actions et de propriétés. À partir de 768 px, il occupe une colonne à droite du corps, en-tête et pied restant pleine largeur ;
   * en dessous, c'est un bloc repliable (fermé par défaut) entre l'en-tête et le corps. Sans volet, la modale ne change pas.
   */
  volet?: ReactNode;
  /** Libellé du bloc repliable sous 768 px. */
  libelleVolet?: string | undefined;
  /** Résumé riche sous le libellé du bloc repliable. */
  resumeVolet?: ReactNode;
}

/**
 * Modale sur l'élément natif `<dialog>` ouvert par `showModal()` : piège de focus, Échap et couche supérieure viennent du navigateur.
 * Le focus revient à l'élément qui avait le focus à l'ouverture.
 */
export function Modale({ ouvert, onOuvert, titre, surtitre, description, taille = 'moyenne', matiere = 'pleine', fermable = true, libelleFermer = 'Fermer', avantFermeture, enteteActions, children, pied, volet, libelleVolet = 'Détails et actions', resumeVolet }: ModaleProps) {
  const { dialogue, demanderFermeture, gestionnaires } = useDialogueNatif({ ouvert, onOuvert, fermable, avantFermeture });
  const blocVolet = useRef<HTMLDetailsElement>(null);
  const aVolet = volet !== undefined && volet !== null && volet !== false;
  const id = useId().replaceAll(':', '');
  const idTitre = `modale-titre-${id}`;
  const idDescription = `modale-description-${id}`;

  // Un seul rendu du volet : le <details> est ouvert d'office à partir de 768 px, repliable en dessous.
  useEffect(() => {
    const d = blocVolet.current;
    return d ? suivreVoletOuvert(d) : undefined;
  }, [aVolet]);

  return (
    <dialog
      ref={dialogue}
      className={classes('rk-modale', matiere === 'verre' && 'rk-modale-verre', taille !== 'moyenne' && `rk-modale-${taille}`, aVolet && 'rk-modale-avec-volet')}
      aria-labelledby={idTitre}
      aria-describedby={description ? idDescription : undefined}
      {...gestionnaires}
    >
      <header className="rk-modale-entete">
        <div className="rk-modale-entete-texte">
          {surtitre !== undefined && surtitre !== null && surtitre !== false && <p className="rk-modale-surtitre">{surtitre}</p>}
          <h2 id={idTitre} className="rk-modale-titre">{titre}</h2>
        </div>
        {enteteActions !== undefined && enteteActions !== null && enteteActions !== false && <div className="rk-modale-entete-actions">{enteteActions}</div>}
        {fermable && (
          <button type="button" className="rk-bouton-icone" aria-label={libelleFermer} onClick={() => demanderFermeture('bouton')}>
            <Pictogramme nom="fermer" />
          </button>
        )}
      </header>
      {aVolet && (
        <details ref={blocVolet} className="rk-modale-volet">
          <summary><span className="rk-modale-volet-entete">{libelleVolet}{resumeVolet !== undefined && resumeVolet !== null && resumeVolet !== false && <span className="rk-modale-volet-resume">{resumeVolet}</span>}</span><span className="rk-modale-volet-chevron"><Pictogramme nom="chevron" /></span></summary>
          <div className="rk-modale-volet-contenu">{volet}</div>
        </details>
      )}
      <div className="rk-modale-corps">
        {description && <p id={idDescription} className="rk-modale-description">{description}</p>}
        {children}
      </div>
      {pied !== undefined && pied !== null && pied !== false && <footer className="rk-modale-pied">{pied}</footer>}
    </dialog>
  );
}
