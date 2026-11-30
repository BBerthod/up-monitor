import type { ReactNode } from 'react';
import { LienRadiank } from './lien';
import { IconeApp, Pictogramme } from './Pictogramme';
import { Bouton } from './Bouton';

export interface PageReglagesProps {
  sections: { id: string; libelle: string; icone?: ReactNode }[];
  sectionActive: string | null;
  hrefSection?: ((id: string) => string) | undefined;
  onSection?: ((id: string) => void) | undefined;
  libelleRetour?: string | undefined;
  /** `null` : aucun `h1` (l'application affiche déjà le titre). */
  titre?: string | null | undefined;
  /** Nom accessible de la `nav` ; absent, `titre`, puis `libelleRetour` (« Réglages » par défaut). */
  libelleNavigation?: string | undefined;
  onRetour?: (() => void) | undefined;
  hrefRetour?: string | undefined;
  children?: ReactNode;
}

/** Navigation de réglages contrôlée par l'application ; `null` présente la liste sur mobile. */
export function PageReglages({ sections, sectionActive, titre = 'Réglages', libelleNavigation, onSection, onRetour, hrefSection, hrefRetour, libelleRetour = 'Réglages', children }: PageReglagesProps) {
  return (
    <div className="rk-reglages" data-vue={sectionActive === null ? 'liste' : 'section'}>
      {titre !== null && <h1 className="rk-reglages-titre">{titre}</h1>}
      <div className="rk-reglages-disposition">
        <nav className="rk-reglages-navigation" aria-label={libelleNavigation ?? titre ?? libelleRetour}>
          <ul className="rk-reglages-liste">{sections.map((s) => <li key={s.id}>{hrefSection ? <LienRadiank className="rk-reglages-lien" href={hrefSection(s.id)} actif={s.id === sectionActive} onClick={() => onSection?.(s.id)}>{s.icone && <IconeApp icone={s.icone} />}{s.libelle}<span className="rk-reglages-chevron"><Pictogramme nom="chevron" /></span></LienRadiank> : <button className="rk-reglages-lien" type="button" aria-current={s.id === sectionActive ? 'page' : undefined} onClick={() => onSection?.(s.id)}>{s.icone && <IconeApp icone={s.icone} />}{s.libelle}<span className="rk-reglages-chevron"><Pictogramme nom="chevron" /></span></button>}</li>)}</ul>
        </nav>
        {sectionActive !== null && <div className="rk-reglages-contenu"><Bouton className="rk-reglages-retour" variante="discret" iconeAvant={<Pictogramme nom="chevron" />} {...(hrefRetour !== undefined ? { href: hrefRetour } : {})} onClick={() => onRetour?.()}>{libelleRetour}</Bouton>{children}</div>}
      </div>
    </div>
  );
}
