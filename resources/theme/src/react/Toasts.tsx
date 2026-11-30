import { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState, useSyncExternalStore, type ReactNode } from 'react';
import { createPortal } from 'react-dom';
import { abonnerModales, modaleDuDessus } from '../charte/modales-ouvertes';
import { LienRadiank } from './lien';
import { Pictogramme } from './Pictogramme';
import type { NouveauToast, Toast } from './types';

/** Nombre maximal de notifications visibles ; les plus anciennes sont retirées au-delà. */
export const MAX_TOASTS = 4;
/** Durée par défaut en millisecondes ; une erreur reste affichée tant qu'on ne la ferme pas. */
export const DUREE_TOAST = 5000;

export interface ContexteToasts {
  toasts: readonly Toast[];
  /** Ajoute une notification et rend son identifiant. */
  ajouter: (toast: NouveauToast) => number;
  retirer: (id: number) => void;
}

type ContexteInterneToasts = ContexteToasts & { executerAction: (id: number) => void };
const ContexteToastsRadiank = createContext<ContexteInterneToasts | null>(null);

/** Porte la file de notifications ; à placer près de la racine, au-dessus de `ZoneToasts` et des composants qui appellent `useToasts()`. */
export function FournisseurToasts({ children }: { children?: ReactNode }) {
  const [toasts, setToasts] = useState<readonly Toast[]>([]);
  // La ref est la file courante, même entre deux rendus : aucun rappel dans un setter rejouable.
  const file = useRef<readonly Toast[]>([]);
  const compteur = useRef(0);
  const ajouter = useCallback(({ message, titre, etat = 'info', duree, action, surFermeture }: NouveauToast): number => {
    const id = ++compteur.current;
    const suite = [...file.current, { id, message, titre, etat, duree: duree ?? (etat === 'erreur' ? 0 : DUREE_TOAST), action, surFermeture }];
    const evinces = suite.slice(0, Math.max(0, suite.length - MAX_TOASTS));
    file.current = suite.slice(-MAX_TOASTS);
    setToasts(file.current);
    for (const toast of evinces) toast.surFermeture?.();
    return id;
  }, []);
  const retirer = useCallback((id: number): void => {
    const toast = file.current.find((t) => t.id === id);
    file.current = file.current.filter((t) => t.id !== id);
    setToasts(file.current);
    toast?.surFermeture?.();
  }, []);
  // L'action (bouton ou lien) quitte d'abord la file sans rappel, même si surClic appelle retirer(id).
  const executerAction = useCallback((id: number): void => {
    const toast = file.current.find((t) => t.id === id);
    if (!toast?.action) return;
    file.current = file.current.filter((t) => t.id !== id);
    setToasts(file.current);
    toast.action.surClic?.();
  }, []);
  const valeur = useMemo(() => ({ toasts, ajouter, retirer, executerAction }), [toasts, ajouter, retirer, executerAction]);
  return <ContexteToastsRadiank value={valeur}>{children}</ContexteToastsRadiank>;
}

/** File de notifications : `toasts`, `ajouter({ message, titre?, etat?, duree?, action? })` qui rend l'identifiant, et `retirer(id)`. */
export function useToasts(): ContexteToasts {
  const contexte = useContext(ContexteToastsRadiank);
  if (!contexte) throw new Error('useToasts : FournisseurToasts absent.');
  return contexte;
}

/** Une notification de `ZoneToasts` : porte sa minuterie, suspendue au survol et au focus. */
function ElementToast({ toast, libelleFermer, onRetirer, surAction, restes }: { toast: Toast; libelleFermer: string; onRetirer: (id: number) => void; surAction: (id: number) => void; restes: Map<number, number> }) {
  const reste = useRef(toast.duree);
  const debut = useRef(0);
  const minuterie = useRef<ReturnType<typeof setTimeout> | undefined>(undefined);
  const pauses = useRef({ survol: false, focus: false });
  const retirerCourant = useRef(onRetirer);
  retirerCourant.current = onRetirer;

  const demarrer = (): void => {
    if (reste.current <= 0 || minuterie.current !== undefined) return;
    debut.current = Date.now();
    minuterie.current = setTimeout(() => retirerCourant.current(toast.id), reste.current);
  };
  const suspendre = (): void => {
    if (minuterie.current === undefined) return;
    clearTimeout(minuterie.current);
    minuterie.current = undefined;
    reste.current -= Date.now() - debut.current;
  };
  const changer = (suite: Partial<typeof pauses.current>): void => {
    Object.assign(pauses.current, suite);
    if (pauses.current.survol || pauses.current.focus) suspendre();
    else demarrer();
  };

  useEffect(() => {
    // Lu ici et non au rendu : l'ancien élément n'a écrit son temps restant qu'au nettoyage de ses effets, qui précède ceux du nouveau.
    reste.current = restes.get(toast.id) ?? reste.current;
    demarrer();
    return () => {
      suspendre();
      restes.set(toast.id, reste.current);
    };
  }, []);

  return (
    <div
      className={`rk-toast rk-toast-${toast.etat}`}
      role={toast.etat === 'erreur' ? 'alert' : 'status'}
      onMouseEnter={() => changer({ survol: true })}
      onMouseLeave={() => changer({ survol: false })}
      onFocus={() => changer({ focus: true })}
      onBlur={() => changer({ focus: false })}
    >
      <span className="rk-toast-icone"><Pictogramme nom={toast.etat} /></span>
      {toast.titre
        ? <div className="rk-toast-corps"><p className="rk-toast-titre">{toast.titre}</p><p className="rk-toast-texte">{toast.message}</p></div>
        : <p className="rk-toast-texte">{toast.message}</p>}
      {toast.action && (toast.action.href !== undefined
        ? <LienRadiank href={toast.action.href} className="rk-bouton rk-bouton-discret rk-toast-action" onClick={() => surAction(toast.id)}>{toast.action.libelle}</LienRadiank>
        : <button type="button" className="rk-bouton rk-bouton-discret rk-toast-action" onClick={() => surAction(toast.id)}>{toast.action.libelle}</button>)}
      <button type="button" className="rk-bouton-icone rk-toast-fermer" aria-label={libelleFermer} onClick={() => onRetirer(toast.id)}>
        <Pictogramme nom="fermer" />
      </button>
    </div>
  );
}

export interface ZoneToastsProps {
  position?: 'bas-droite' | 'haut-droite' | undefined;
  libelle?: string | undefined;
  libelleFermer?: string | undefined;
}

/**
 * Zone d'affichage des notifications du `FournisseurToasts` : à monter une fois, près de la racine. Elles n'expirent que tant qu'elle est montée.
 * Tant qu'une modale est ouverte, la zone se rend dans son `<dialog>` (popover manuel, couche supérieure) : le reste de la page est inerte, pas elle.
 */
export function ZoneToasts({ libelle = 'Notifications', libelleFermer = 'Fermer', position = 'bas-droite' }: ZoneToastsProps) {
  const contexte = useContext(ContexteToastsRadiank);
  if (!contexte) throw new Error('ZoneToasts : FournisseurToasts absent.');
  const { toasts, retirer, executerAction } = contexte;
  const dessus = useSyncExternalStore(abonnerModales, modaleDuDessus, () => null);
  const zone = useRef<HTMLDivElement>(null);
  // Le déplacement remonte les notifications : le temps restant de chacune passe par cette table pour que sa minuterie reprenne où elle en était.
  const restes = useRef(new Map<number, number>());

  useEffect(() => {
    const el = zone.current;
    // Garde pour les environnements sans API popover.
    if (dessus && el && typeof el.showPopover === 'function') el.showPopover();
  }, [dessus]);
  useEffect(() => {
    for (const id of restes.current.keys()) if (!toasts.some((t) => t.id === id)) restes.current.delete(id);
  }, [toasts]);

  const contenu = (
    <div
      ref={zone}
      className={`rk-toasts${position === 'haut-droite' ? ' rk-toasts-haut' : ''}`}
      popover={dessus ? 'manual' : undefined}
      role="region"
      aria-label={libelle}
    >
      {toasts.map((t) => (
        <ElementToast key={t.id} toast={t} libelleFermer={libelleFermer} onRetirer={retirer} surAction={executerAction} restes={restes.current} />
      ))}
    </div>
  );
  return dessus ? createPortal(contenu, dessus) : contenu;
}
