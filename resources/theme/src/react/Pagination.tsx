import { type ComponentPropsWithoutRef, type MouseEvent } from 'react';
import { entreesPagination } from '../charte/pagination';
import { LienRadiank } from './lien';
import { classes } from './types';

export type PaginationProps = Omit<ComponentPropsWithoutRef<'nav'>, 'onChange'> & {
  /** Page courante, 1-indexée. */
  page?: number | undefined;
  nombrePages: number;
  onChange?: ((page: number) => void) | undefined;
  /** Nom accessible de la `nav` (« Pagination » par défaut). */
  libelle?: string | undefined;
  /** Mode lien (pagination serveur) : adresse de chaque page. Chaque entrée est un `LienRadiank` et `onChange` ne part plus. */
  lien?: ((page: number) => string) | undefined;
  /** Texte du bouton ou lien Précédent. */
  libellePrecedent?: string | undefined;
  /** Texte du bouton ou lien Suivant. */
  libelleSuivant?: string | undefined;
  /** Résumé affiché sous 640 px (« Page X sur Y »). */
  libelleResume?: ((courante: number, total: number) => string) | undefined;
  /** Nom accessible de chaque numéro de page. */
  libellePage?: ((page: number) => string) | undefined;
};

/**
 * Pagination (`nav.rk-pagination`) : Précédent, numéros avec ellipses, Suivant. Sous 640 px, seuls Précédent, « page X sur Y » et Suivant restent visibles.
 * Rien n'est rendu si `nombrePages` vaut 1 ou moins.
 */
export function Pagination({ page = 1, nombrePages, onChange, libelle = 'Pagination', lien, libellePrecedent = 'Précédent', libelleSuivant = 'Suivant', libelleResume = (c, t) => `Page ${c} sur ${t}`, libellePage = (p) => `Page ${p}`, className, ...reste }: PaginationProps) {
  if (nombrePages <= 1) return null;
  const courante = Math.min(Math.max(Math.trunc(page), 1), nombrePages);
  const entrees = entreesPagination(courante, nombrePages);
  const precedente = Math.max(courante - 1, 1);
  const suivante = Math.min(courante + 1, nombrePages);
  const aller = (cible: number): void => { if (!lien && cible !== courante) onChange?.(cible); };
  /** Un lien désactivé garde son adresse (le routeur en a besoin) mais ne navigue pas. */
  const bloquer = (e: MouseEvent): void => e.preventDefault();
  const borne = (desactive: boolean, cible: number, nom: string, texte: string) => lien
    ? <LienRadiank href={lien(cible)} actif={false} className={`rk-pagination-lien ${nom}`} aria-disabled={desactive ? 'true' : undefined} tabIndex={desactive ? -1 : undefined} onClick={desactive ? bloquer : undefined}>{texte}</LienRadiank>
    : <button type="button" className={`rk-pagination-lien ${nom}`} disabled={desactive} onClick={() => aller(cible)}>{texte}</button>;
  return <nav {...reste} className={classes('rk-pagination', className)} aria-label={libelle}>
    <ul className="rk-pagination-liste">
      <li>{borne(courante <= 1, precedente, 'rk-pagination-precedent', libellePrecedent)}</li>
      <li className="rk-pagination-resume">{libelleResume(courante, nombrePages)}</li>
      {entrees.map((e, i) => e === 'ellipse'
        ? <li key={`ellipse-${i}`} className="rk-pagination-numero rk-pagination-ellipse" aria-hidden="true">…</li>
        : <li key={e} className="rk-pagination-numero">{lien
          ? <LienRadiank href={lien(e)} actif={e === courante} className="rk-pagination-lien" aria-label={libellePage(e)}>{e}</LienRadiank>
          : <button type="button" className="rk-pagination-lien" aria-label={libellePage(e)} aria-current={e === courante ? 'page' : undefined} onClick={() => aller(e)}>{e}</button>}</li>)}
      <li>{borne(courante >= nombrePages, suivante, 'rk-pagination-suivant', libelleSuivant)}</li>
    </ul>
  </nav>;
}
