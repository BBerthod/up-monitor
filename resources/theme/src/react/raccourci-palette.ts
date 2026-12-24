import { useCallback, useEffect, useState } from 'react';
import { estRaccourciPalette } from '../charte/raccourci-palette';

/**
 * État d'ouverture d'une `PaletteCommandes` (`ouvert={ouvert} onFermer={fermer}`), ouverte et refermée par ⌘K ou Ctrl+K.
 * Le raccourci est ignoré quand le focus est dans un champ éditable autre que la palette. L'écouteur est posé au montage et retiré au démontage.
 */
export function useRaccourciPalette(): { ouvert: boolean; ouvrir: () => void; fermer: () => void; basculer: () => void } {
  const [ouvert, setOuvert] = useState(false);
  const ouvrir = useCallback(() => setOuvert(true), []);
  const fermer = useCallback(() => setOuvert(false), []);
  const basculer = useCallback(() => setOuvert((o) => !o), []);
  useEffect(() => {
    const surTouche = (e: KeyboardEvent): void => {
      if (!estRaccourciPalette(e, document.activeElement)) return;
      e.preventDefault();
      setOuvert((o) => !o);
    };
    document.addEventListener('keydown', surTouche);
    return () => document.removeEventListener('keydown', surTouche);
  }, []);
  return { ouvert, ouvrir, fermer, basculer };
}
