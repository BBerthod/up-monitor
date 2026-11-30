import { useEffect, useRef, useState } from 'react';
import { monterReliefVivant } from '../charte/relief-vivant-pilote';

/**
 * Relief vivant des pages hors application (voir `docs/adr/0001-relief-vivant.md`) : les courbes de niveau se déforment lentement sur un canvas,
 * dessinées dans un worker quand le navigateur le permet, huit images par seconde. Couleur sur `--trait-relief`, opacité sur `--relief-opacite`,
 * relues au changement de thème. Pause quand l'onglet est masqué, quand la fenêtre perd le focus et quand le canvas sort de l'écran ;
 * une seule image sous `prefers-reduced-motion`. Sous 768 px ou sans canvas 2D, l'image fixe `relief-fixe.svg`.
 * Ne pas l'utiliser derrière une coque d'application : `ReliefTopo` y reste la règle.
 */
export function ReliefVivant() {
  const racine = useRef<HTMLDivElement>(null);
  const [fixe, setFixe] = useState(false);
  // Le canvas est posé par le pilote, hors de l'arbre React : un canvas transféré au worker ne se réutilise pas.
  useEffect(() => (racine.current ? monterReliefVivant(racine.current, setFixe) : undefined), []);
  return <div ref={racine} aria-hidden="true" data-relief className={fixe ? 'relief-topo relief-vivant relief-vivant-fixe' : 'relief-topo relief-vivant'} />;
}
