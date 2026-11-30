import type { ReactNode } from 'react';
import { ICONES } from '../charte/icones';

export type NomPictogramme = string;

/** Pictogrammes internes des composants (trait de 2, repère de 24), décoratifs. Mêmes tracés que la version Vue, lus dans le catalogue `ICONES`. */
export function Pictogramme({ nom }: { nom: NomPictogramme }) {
  return (
    <svg className="rk-icone" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true" focusable="false" dangerouslySetInnerHTML={{ __html: (ICONES as Record<string, string>)[nom] ?? '' }} />
  );
}

/** Boîte `.rk-icone` autour d'un pictogramme fourni par l'application. */
export function IconeApp({ icone }: { icone: ReactNode }) {
  return (
    <span className="rk-icone" aria-hidden="true" style={{ display: 'inline-grid', placeItems: 'center' }}>
      {icone}
    </span>
  );
}
