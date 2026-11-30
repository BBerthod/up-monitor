/**
 * Modes de `ReliefTopo` : `trace` (défaut) dessine les courbes une fois à l'arrivée puis ne bouge plus, `calme` anime 10 s puis se met en pause,
 * `continu` anime sans fin (comportement de la 0.7.3), `fixe` n'anime jamais. `calme` et `continu` sont déconseillés derrière des cartes en verre
 * (`backdrop-filter`) : la dérive les fait scintiller.
 */
export type ModeRelief = 'trace' | 'calme' | 'continu' | 'fixe';

/** Durée de la dérive en mode `calme`, après le montage puis après chaque retour du focus sur la fenêtre. */
export const DUREE_CALME_MS = 10_000;

type Fenetre = Pick<Window, 'addEventListener' | 'removeEventListener'>;

/**
 * Pilote la pause de la dérive du relief, commune à la version Vue et à la version React : `definir(true)` demande la pause
 * (classe `.rk-en-pause`), `definir(false)` la reprise. Renvoie la fonction qui retire minuterie et écouteurs (démontage ou changement de mode).
 * - `continu` : jamais de pause ici (la pause d'onglet masqué reste gérée par le composant).
 * - `fixe` et `trace` : pause permanente, sans minuterie ni écouteur (le tracé d'arrivée de `trace` ne passe pas par cette pause).
 * - `calme` : dérive pendant `DUREE_CALME_MS` dès l'appel, puis pause ; elle repart pour la même durée quand la fenêtre retrouve le focus et s'arrête à sa perte.
 */
export function piloterDerive(mode: ModeRelief, definir: (enPause: boolean) => void, fenetre: Fenetre = window): () => void {
  if (mode !== 'calme') {
    definir(mode !== 'continu');
    return () => undefined;
  }
  let minuterie: ReturnType<typeof setTimeout> | undefined;
  const arreter = (): void => {
    if (minuterie !== undefined) clearTimeout(minuterie);
    minuterie = undefined;
  };
  const demarrer = (): void => {
    arreter();
    definir(false);
    minuterie = setTimeout(() => {
      minuterie = undefined;
      definir(true);
    }, DUREE_CALME_MS);
  };
  const perdre = (): void => {
    arreter();
    definir(true);
  };
  fenetre.addEventListener('focus', demarrer);
  fenetre.addEventListener('blur', perdre);
  demarrer();
  return () => {
    arreter();
    fenetre.removeEventListener('focus', demarrer);
    fenetre.removeEventListener('blur', perdre);
  };
}
