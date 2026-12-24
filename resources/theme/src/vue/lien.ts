import { inject, provide, type Component, type InjectionKey } from 'vue';

/** Composant de lien d'une application (`RouterLink` de vue-router, `Link` d'Inertia, ou `a`), la prop qui porte l'adresse et le test de page courante. */
export type LienRadiank = {
  composant: Component | string;
  prop: 'to' | 'href';
  /** Vrai quand `href` est la page courante : le lien porte alors `aria-current="page"`. */
  actif?: ((href: string) => boolean) | undefined;
};

export const CLE_LIEN_RADIANK: InjectionKey<LienRadiank> = Symbol('lien-radiank');

/** Sans fournisseur, les composants rendent un `<a href>` ordinaire. */
export const LIEN_PAR_DEFAUT: LienRadiank = { composant: 'a', prop: 'href' };

/** À appeler dans le composant racine de l'application (ou dans `setup` d'une page) pour brancher son routeur. */
export function fournirLienRadiank(lien: LienRadiank): void {
  provide(CLE_LIEN_RADIANK, lien);
}

export function utiliserLienRadiank(): LienRadiank {
  return inject(CLE_LIEN_RADIANK, LIEN_PAR_DEFAUT);
}
