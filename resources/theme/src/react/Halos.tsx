import type { CSSProperties } from 'react';

const STYLE = { '--accent-produit': 'var(--accent-plein)' } as CSSProperties;

/** Deux halos radiaux (`.halos`) derrière le relief, teintés par l'accent du produit. À poser dans un conteneur de fond (voir CoqueRadiank). */
export function Halos() {
  return <div className="halos" aria-hidden="true" data-halos style={STYLE} />;
}
