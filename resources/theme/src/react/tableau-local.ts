import { useCallback, useMemo, useState } from 'react';
import { libellePlage, paginer, trierLignes, type OptionsTriLocal } from '../charte/tableau-local';
import type { TriTableau } from './types';

export type OptionsTableauLocalReact<T> = OptionsTriLocal<T> & {
  triInitial?: TriTableau | null | undefined;
  /** Taille de page initiale (20 par défaut) ; ensuite `setParPage` la pilote. */
  parPage?: number | undefined;
};

/**
 * Tri et pagination côté client d'un `Tableau` : `tri` et `onTri={setTri}` pour `Tableau`, `page` et `onChange={setPage}` pour `Pagination`,
 * `lignesAffichees` dans `lignes`, `nombrePages` dans `Pagination`. `plage` est le libellé « 1–20 sur 134 ».
 * `setTri` et `setParPage` ramènent la page à 1 ; quand les lignes changent de nombre, `page` est rebornée.
 * Pour de gros volumes ou une pagination par lien, trier et paginer côté serveur.
 * `valeur` et `comparateurs` sont des dépendances du tri : les garder stables (hors du rendu ou `useCallback` / `useMemo`) évite de retrier à chaque rendu.
 */
export function useTableauLocal<T>(lignes: readonly T[], options: OptionsTableauLocalReact<T> = {}) {
  const { triInitial, parPage: parPageInitial, valeur, comparateurs } = options;
  const [tri, setTriEtat] = useState<TriTableau | null>(triInitial ?? null);
  const [pageDemandee, setPage] = useState(1);
  const [parPage, setParPageEtat] = useState(parPageInitial ?? 20);
  const triees = useMemo(() => trierLignes(lignes, tri, { valeur, comparateurs }), [lignes, tri, valeur, comparateurs]);
  const decoupe = useMemo(() => paginer(triees, pageDemandee, parPage), [triees, pageDemandee, parPage]);
  const setTri = useCallback((suivant: TriTableau | null) => {
    setTriEtat(suivant);
    setPage(1);
  }, []);
  const setParPage = useCallback((suivant: number) => {
    setParPageEtat(suivant);
    setPage(1);
  }, []);
  return {
    tri,
    setTri,
    page: decoupe.page,
    setPage,
    parPage,
    setParPage,
    lignesAffichees: decoupe.lignes,
    nombrePages: decoupe.nombrePages,
    plage: useMemo(() => libellePlage(decoupe), [decoupe]),
    total: decoupe.total,
  };
}
