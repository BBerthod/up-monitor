/**
 * Garde le `<details>` du volet d'une modale ouvert à partir de 768 px (le volet y est une colonne, sans en-tête repliable)
 * et le referme sous 768 px, où il redevient un bloc repliable que l'utilisateur ouvre et ferme à sa guise.
 * Rend la fonction qui retire l'écoute. Sans `matchMedia` (rendu serveur), le volet garde son état natif.
 */
export function suivreVoletOuvert(volet: HTMLDetailsElement): () => void {
  if (typeof window === 'undefined' || typeof window.matchMedia !== 'function') return () => undefined;
  const etroit = window.matchMedia('(max-width: 767px)');
  const appliquer = (): void => {
    volet.open = !etroit.matches;
  };
  appliquer();
  etroit.addEventListener('change', appliquer);
  return () => etroit.removeEventListener('change', appliquer);
}
