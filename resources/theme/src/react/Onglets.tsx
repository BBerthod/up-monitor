import { useEffect, useId, useRef, type KeyboardEvent, type ReactNode } from 'react';
import { navigationItinerante } from '../charte/clavier';
import { suivreDebord } from '../charte/debord-onglets';
import { type OngletsProps } from './types';

/** Ramène l'onglet actif au centre de la liste, sans faire défiler la page. Pas d'animation si le mouvement est réduit. */
function montrerActif(barre: HTMLElement | null): void {
  const actif = barre?.querySelector<HTMLElement>('[role="tab"][aria-selected="true"]');
  if (!barre || !actif || typeof barre.scrollTo !== 'function') return;
  const b = barre.getBoundingClientRect();
  const a = actif.getBoundingClientRect();
  const reduit = typeof window.matchMedia === 'function' && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  barre.scrollTo({ left: barre.scrollLeft + a.left - b.left - (b.width - a.width) / 2, behavior: reduit ? 'auto' : 'smooth' });
}

export function Onglets({ onglets, libelle, valeur, onChange, panneau = true, children }: OngletsProps) {
  const base = `onglets-${useId()}`;
  const idOnglet = (id: string): string => `${base}-onglet-${id}`;
  const idPanneau = `${base}-panneau`;
  const liste = useRef<HTMLDivElement>(null);

  /** L'onglet sélectionné : absent si la valeur ne désigne aucun onglet. */
  const courant = onglets.find((o) => o.id === valeur)?.id;
  /** Tabulation itinérante : l'actif, à défaut le premier onglet utilisable, pour que la liste reste atteignable. */
  const focalisable = courant ?? onglets.find((o) => !o.desactive)?.id;

  useEffect(() => montrerActif(liste.current), [courant]);

  /** Indice de débordement : `data-debord-debut` / `data-debord-fin` sur la liste, pour le fondu de bord du CSS. */
  const suivi = useRef<ReturnType<typeof suivreDebord>>(undefined);
  useEffect(() => {
    if (!liste.current) return undefined;
    const s = suivreDebord(liste.current);
    suivi.current = s;
    return () => { s.arreter(); suivi.current = undefined; };
  }, []);
  const contenuListe = onglets.map((o) => `${o.libelle}\u0000${o.compte ?? ''}`).join('\u0001');
  useEffect(() => suivi.current?.mesurer(), [contenuListe]);

  const choisir = (id: string): void => { if (id !== valeur) onChange?.(id); };

  /** Motif APG, activation automatique : le focus suit et la sélection change, en sautant les onglets désactivés. */
  function clavier(e: KeyboardEvent<HTMLDivElement>): void {
    if (e.altKey || e.ctrlKey || e.metaKey || e.shiftKey) return;
    const boutons = Array.from(liste.current?.querySelectorAll<HTMLButtonElement>('[role="tab"]') ?? []);
    const depart = boutons.indexOf((e.target as HTMLElement).closest<HTMLButtonElement>('[role="tab"]') as HTMLButtonElement);
    const n = onglets.length;
    if (depart < 0 || n !== boutons.length) return;
    if (!['ArrowRight', 'ArrowLeft', 'Home', 'End'].includes(e.key)) return;
    e.preventDefault();
    const cible = navigationItinerante({ touche: e.key, indice: depart, nombre: n, orientation: 'horizontale', desactives: (j) => onglets[j]?.desactive === true });
    if (cible === null) return;
    boutons[cible]?.focus();
    choisir(onglets[cible]!.id);
  }

  const contenu: ReactNode = courant === undefined ? null : typeof children === 'function' ? children(courant) : children;
  return <div className="rk-onglets">
    <div ref={liste} role="tablist" className="rk-onglets-liste verre" aria-label={libelle} onKeyDown={clavier}>
      {onglets.map((o) => <button key={o.id} id={idOnglet(o.id)} type="button" role="tab" className="rk-onglet" aria-selected={o.id === courant} aria-controls={panneau && o.id === courant ? idPanneau : undefined} tabIndex={o.id === focalisable ? 0 : -1} disabled={o.desactive} onClick={() => choisir(o.id)}>
        {o.libelle}{o.compte !== undefined && <span className="rk-onglet-compte">{o.compte}</span>}
      </button>)}
    </div>
    {panneau && courant !== undefined && <div id={idPanneau} role="tabpanel" className="rk-onglets-panneau" aria-labelledby={idOnglet(courant)} tabIndex={0}>{contenu}</div>}
  </div>;
}
