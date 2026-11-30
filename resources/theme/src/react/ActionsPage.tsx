import { useEffect, useState, type ReactNode } from 'react';
import { createPortal } from 'react-dom';

export type ActionsPageProps = {
  /** Sélecteur de la zone d'actions de l'en-tête, posée par `CoqueRadiank`. */
  cible?: string | undefined;
  children?: ReactNode;
};

/**
 * Actions de niveau page. À partir de 1024 px elles passent dans la zone d'actions de l'en-tête (élément `cible`, posé par `CoqueRadiank`) ;
 * sinon, ou si la zone est absente, elles restent en haut du contenu, accessibles au toucher.
 */
export function ActionsPage({ cible = '#actions-page', children }: ActionsPageProps) {
  const [zone, setZone] = useState<Element | null>(null);

  useEffect(() => {
    const requete = typeof window.matchMedia === 'function' ? window.matchMedia('(min-width: 1024px)') : null;
    const actualiser = (): void => setZone(requete?.matches ? document.querySelector(cible) : null);
    requete?.addEventListener('change', actualiser);
    actualiser();
    return () => requete?.removeEventListener('change', actualiser);
  }, [cible]);

  if (zone) return createPortal(children, zone);
  return (
    <div className="entete-actions" style={{ flexWrap: 'wrap', justifyContent: 'flex-end' }} data-actions-page="">
      {children}
    </div>
  );
}
