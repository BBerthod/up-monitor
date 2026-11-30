import type { CSSProperties, KeyboardEvent, MouseEvent } from 'react';
import { classes, type CleTableau, type ColonneTableau, type TableauProps } from './types';

// Tri contrôlé : l'application met à jour les props et l'ordre des lignes.
export function Tableau<T>({ colonnes, lignes, cleLigne, libelle, tri, onTri, legende, legendeVisible = false, compact = false, collant = false, premiereCollante = false, hauteurMax, largeurMin, disposition = 'auto', empilerMobile = false, chargement = false, lignesSquelette = 5, vide = 'Aucune donnée', selection, ligneCliquable = false, onLigne, pied, totaux }: TableauProps<T>) {
  const cle = (ligne: T): CleTableau => typeof cleLigne === 'function' ? cleLigne(ligne) : ligne[cleLigne] as CleTableau;
  const classeColonne = (colonne: ColonneTableau<T>) => classes(colonne.numerique && 'rk-col-num', colonne.alignement === 'droite' && 'rk-col-droite', colonne.principale && 'rk-col-principale', colonne.collante && 'rk-col-collante');
  // Empilé, les éléments du tableau passent en `display: block` : les rôles explicites gardent la sémantique de tableau aux lecteurs d'écran.
  const role = (nom: string): string | undefined => empilerMobile ? nom : undefined;
  const libelleDe = (colonne: ColonneTableau<T>): string | undefined => empilerMobile ? colonne.libelle : undefined;
  const trier = (champ: string): void => onTri?.(tri?.cle !== champ ? { cle: champ, sens: 'asc' } : tri.sens === 'asc' ? { cle: champ, sens: 'desc' } : null);
  const activer = (e: MouseEvent<HTMLTableRowElement> | KeyboardEvent<HTMLTableRowElement>, ligne: T): void => {
    if (!ligneCliquable || (e.target as Element).closest('a, button, input, select, textarea, [contenteditable], [role="button"], [role="link"]')) return;
    if ('key' in e) {
      if (e.key !== 'Enter' || e.target !== e.currentTarget) return;
      e.preventDefault();
    }
    onLigne?.(ligne);
  };
  return (
    <div>
      <div style={{ '--tableau-hauteur-max': hauteurMax } as CSSProperties} className="rk-tableau-cadre" tabIndex={0} role="region" aria-label={libelle} aria-busy={chargement}>
        <table className={classes('rk-tableau', compact && 'rk-tableau-compact', collant && 'rk-tableau-collant', premiereCollante && 'rk-tableau--premiere-collante', disposition === 'fixe' && 'rk-tableau--fixe', empilerMobile && 'rk-tableau--empile')} style={{ '--rk-tableau-largeur-min': largeurMin } as CSSProperties} role={role('table')}>
          {legende && <caption className={legendeVisible ? undefined : 'rk-tableau-legende-masquee'}>{legende}</caption>}
          <thead role={role('rowgroup')}><tr role={role('row')}>{colonnes.map((colonne) => (
            <th key={colonne.cle} scope="col" role={role('columnheader')} className={classeColonne(colonne)} style={{ width: colonne.largeur }} aria-sort={colonne.triable ? tri?.cle === colonne.cle ? tri.sens === 'asc' ? 'ascending' : 'descending' : 'none' : undefined}>
              {colonne.triable ? <button type="button" className="rk-tri" onClick={() => trier(colonne.cle)}>{colonne.libelle}<svg className="rk-tri-chevron" aria-hidden="true" width="12" height="12" viewBox="0 0 12 12" fill="none" stroke="currentColor"><path d="m3 4.5 3 3 3-3" /></svg></button> : colonne.libelle}
            </th>
          ))}</tr></thead>
          <tbody role={role('rowgroup')}>
            {chargement ? Array.from({ length: lignesSquelette }, (_, n) => <tr key={n} className="rk-tableau-squelette" aria-hidden="true" role={role('row')}>{colonnes.map((colonne) => <td key={colonne.cle} className={classeColonne(colonne)} role={role('cell')} data-libelle={libelleDe(colonne)}><span /></td>)}</tr>) : lignes.length === 0 ? <tr role={role('row')}><td className="rk-tableau-vide" role={role('cell')} colSpan={colonnes.length}><span className="rk-tableau-vide-message">{vide}</span></td></tr> : lignes.map((ligne) => (
              <tr key={cle(ligne)} role={role('row')} aria-selected={selection ? selection.includes(cle(ligne)) : undefined} className={classes(ligneCliquable && 'rk-ligne-lien')} tabIndex={ligneCliquable ? 0 : undefined} onClick={(e) => activer(e, ligne)} onKeyDown={(e) => activer(e, ligne)}>
                {colonnes.map((colonne) => <td key={colonne.cle} className={classeColonne(colonne)} role={role('cell')} data-libelle={libelleDe(colonne)}>{colonne.tronquee ? <span className="rk-cellule-tronquee" style={{ maxWidth: colonne.largeur ?? '20rem' }}>{colonne.rendu ? colonne.rendu(ligne) : String(ligne[colonne.cle as keyof T] ?? '')}</span> : colonne.rendu ? colonne.rendu(ligne) : String(ligne[colonne.cle as keyof T] ?? '')}</td>)}
              </tr>
            ))}
          </tbody>
          {totaux != null && <tfoot role={role('rowgroup')}>{totaux}</tfoot>}
        </table>
      </div>
      {pied != null && <div className="rk-tableau-pied">{pied}</div>}
    </div>
  );
}
