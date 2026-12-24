/**
 * Entrées de `Pagination`, partagées par la version Vue et la version React.
 * Toujours la première page, la dernière, et la page courante avec un voisin de chaque côté ; `'ellipse'` marque
 * chaque trou. Un trou d'une seule page n'est pas remplacé par une ellipse : la page elle-même est affichée.
 */
export type EntreePagination = number | 'ellipse';

export function entreesPagination(page: number, nombrePages: number): EntreePagination[] {
  const courante = Math.min(Math.max(Math.trunc(page), 1), Math.max(nombrePages, 1));
  const gardees = [...new Set([1, courante - 1, courante, courante + 1, nombrePages])].filter((n) => n >= 1 && n <= nombrePages).sort((a, b) => a - b);
  const entrees: EntreePagination[] = [];
  gardees.forEach((n, i) => {
    const precedente = gardees[i - 1];
    if (precedente !== undefined && n - precedente === 2) entrees.push(precedente + 1);
    else if (precedente !== undefined && n - precedente > 2) entrees.push('ellipse');
    entrees.push(n);
  });
  return entrees;
}
