import { useEffect, useRef, type ReactNode } from 'react';
import { suivreDebord, type SuiviDebord } from '../charte/debord-onglets';
import { LienRadiank } from './lien';
import { IconeApp } from './Pictogramme';

export interface PageReglagesProps {
  sections: { id: string; libelle: string; icone?: ReactNode }[];
  sectionActive: string | null;
  hrefSection?: ((id: string) => string) | undefined;
  onSection?: ((id: string) => void) | undefined;
  /** Libellé de secours de la navigation quand le titre et libelleNavigation sont absents. */
  libelleRetour?: string | undefined;
  /** `null` : aucun `h1` (l'application affiche déjà le titre). */
  titre?: string | null | undefined;
  /** Nom accessible de la `nav` ; absent, `titre`, puis `libelleRetour` (« Réglages » par défaut). */
  libelleNavigation?: string | undefined;
  /** @deprecated La navigation de section reste visible. Ce rappel n’est plus appelé. */
  onRetour?: (() => void) | undefined;
  /** @deprecated Le bouton de retour a été retiré. Cette adresse est ignorée. */
  hrefRetour?: string | undefined;
  children?: ReactNode;
}

/** Navigation de réglages contrôlée par l'application. */
export function PageReglages({
  sections, sectionActive, titre = 'Réglages', libelleNavigation, onSection, hrefSection,
  libelleRetour = 'Réglages', children,
}: PageReglagesProps) {
  const liste = useRef<HTMLUListElement>(null);
  const suivi = useRef<SuiviDebord>(undefined);
  useEffect(() => {
    if (!liste.current) return;
    const debord = suivreDebord(liste.current);
    suivi.current = debord;
    return () => { debord.arreter(); suivi.current = undefined; };
  }, []);
  useEffect(() => suivi.current?.mesurer(), [sections]);
  return (
    <div className="rk-reglages" data-vue={sectionActive === null ? 'liste' : 'section'}>
      {titre !== null && <h1 className="rk-reglages-titre">{titre}</h1>}
      <div className="rk-reglages-disposition">
        <nav className="rk-reglages-navigation" aria-label={libelleNavigation ?? titre ?? libelleRetour}>
          <ul ref={liste} className="rk-reglages-liste rk-onglets-liste" role="list">
            {sections.map((s) => {
              const contenu = <>{s.icone && <IconeApp icone={s.icone} />}{s.libelle}</>;
              const commun = { className: 'rk-reglages-lien rk-onglet', onClick: () => onSection?.(s.id) };
              const actif = s.id === sectionActive;
              return <li key={s.id}>{hrefSection
                ? <LienRadiank {...commun} href={hrefSection(s.id)} actif={actif}>{contenu}</LienRadiank>
                : <button {...commun} type="button" aria-current={actif ? 'page' : undefined}>{contenu}</button>}
              </li>;
            })}
          </ul>
        </nav>
        {sectionActive !== null && <div className="rk-reglages-contenu">{children}</div>}
      </div>
    </div>
  );
}
