/**
 * Largeur de mise en page de la bulle. Cachée, la bulle est réduite à un point par `transform: scale(0)` : `getBoundingClientRect` rendrait 0,
 * `offsetWidth` ignore la transformation. Sans mise en page (happy-dom), on retombe sur le rectangle.
 */
export function largeurBulle(bulle: HTMLElement): number {
  return bulle.offsetWidth || bulle.getBoundingClientRect().width;
}

/**
 * Bords horizontaux entre lesquels une bulle doit rester : la largeur visible du document (hors barre de défilement), réduite par chaque ancêtre qui défile ou rogne (`overflow-x` autre que `visible`),
 * comme le corps d'une modale. Sans cela, une bulle affichée près du bord d'un conteneur ou d'une page avec barre de défilement y ferait apparaître un défilement horizontal.
 */
export function limitesHorizontales(zone: HTMLElement): { gauche: number; droite: number } {
  let gauche = 0;
  let droite = document.documentElement.clientWidth || window.innerWidth;
  for (let parent = zone.parentElement; parent && parent !== document.body && parent !== document.documentElement; parent = parent.parentElement) {
    if (!/^(auto|scroll|hidden|clip|overlay)$/.test(getComputedStyle(parent).overflowX)) continue;
    const r = parent.getBoundingClientRect();
    gauche = Math.max(gauche, r.left + parent.clientLeft);
    droite = Math.min(droite, r.left + parent.clientLeft + parent.clientWidth);
  }
  return { gauche, droite };
}
