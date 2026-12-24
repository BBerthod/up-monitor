/** Positionne la bulle, avec un écart cible et une marge de fenêtre de 12 px. */
export function placerParcours(cible: HTMLElement | null, bulle: HTMLElement): void {
  const b = bulle.getBoundingClientRect();
  const marge = 12;
  if (!cible) {
    bulle.style.left = `${Math.max(marge, (innerWidth - b.width) / 2)}px`;
    bulle.style.top = `${Math.max(marge, (innerHeight - b.height) / 2)}px`;
    delete bulle.dataset.cote;
    bulle.style.removeProperty('--rk-parcours-fleche-x');
    bulle.style.removeProperty('--rk-parcours-fleche-y');
    return;
  }
  const r = cible.getBoundingClientRect();
  const espaces = {
    bas: innerHeight - r.bottom - b.height - 2 * marge,
    haut: r.top - b.height - 2 * marge,
    droite: innerWidth - r.right - b.width - 2 * marge,
    gauche: r.left - b.width - 2 * marge,
  };
  const cotes = Object.keys(espaces) as (keyof typeof espaces)[];
  const cote =
    cotes.find((c) => espaces[c] >= 0) ??
    cotes.reduce((meilleur, c) => (espaces[c] > espaces[meilleur] ? c : meilleur));
  let x = r.left + (r.width - b.width) / 2;
  let y = r.bottom + marge;
  if (cote === 'haut') y = r.top - b.height - marge;
  if (cote === 'droite' || cote === 'gauche') {
    x = cote === 'droite' ? r.right + marge : r.left - b.width - marge;
    y = r.top + (r.height - b.height) / 2;
  }
  x = Math.max(marge, Math.min(x, innerWidth - b.width - marge));
  y = Math.max(marge, Math.min(y, innerHeight - b.height - marge));
  bulle.style.left = `${x}px`;
  bulle.style.top = `${y}px`;
  bulle.dataset.cote = cote;
  const flecheX = Math.max(20, Math.min(r.left + r.width / 2 - x, b.width - 20));
  const flecheY = Math.max(20, Math.min(r.top + r.height / 2 - y, b.height - 20));
  bulle.style.setProperty('--rk-parcours-fleche-x', `${flecheX}px`);
  bulle.style.setProperty('--rk-parcours-fleche-y', `${flecheY}px`);

}

/** Anneau non interactif, mis à jour avec la bulle. */
export function placerAnneauParcours(cible: HTMLElement, anneau: HTMLElement): void {
  const rect = cible.getBoundingClientRect();
  const marge = 4;
  anneau.style.left = `${rect.left - marge}px`;
  anneau.style.top = `${rect.top - marge}px`;
  anneau.style.width = `${rect.width + marge * 2}px`;
  anneau.style.height = `${rect.height + marge * 2}px`;
}
