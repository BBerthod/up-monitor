import { createContext, createElement, useContext, useMemo, type ComponentPropsWithoutRef, type ElementType, type ReactNode } from 'react';

/** Composant de lien d'une application (`Link` d'un routeur, ou `a`), la prop qui porte l'adresse et le test de page courante. */
export interface LienRadiankContext {
  composant: ElementType;
  prop: 'to' | 'href';
  /** Vrai quand `href` est la page courante : le lien porte alors `aria-current="page"`. */
  actif?: ((href: string) => boolean) | undefined;
}

/** Sans fournisseur, les composants rendent un `<a href>` ordinaire. */
export const LIEN_PAR_DEFAUT: LienRadiankContext = { composant: 'a', prop: 'href' };

export const ContexteLienRadiank = createContext<LienRadiankContext>(LIEN_PAR_DEFAUT);

export function FournisseurLienRadiank({ composant = 'a', prop = 'href', actif, children }: Partial<LienRadiankContext> & { children?: ReactNode }) {
  const valeur = useMemo<LienRadiankContext>(() => ({ composant, prop, actif }), [composant, prop, actif]);
  return <ContexteLienRadiank value={valeur}>{children}</ContexteLienRadiank>;
}

export type LienRadiankProps = Omit<ComponentPropsWithoutRef<'a'>, 'href'> & {
  href: string;
  /** Force l'état courant ; absent, le test `actif` du fournisseur décide. */
  actif?: boolean | undefined;
};

/** Lien interne : le composant et la prop d'adresse viennent du fournisseur, `a` et `href` par défaut. */
export function LienRadiank({ href, actif, ...reste }: LienRadiankProps) {
  const lien = useContext(ContexteLienRadiank);
  const courant = actif ?? lien.actif?.(href) ?? false;
  return createElement(lien.composant, { [lien.prop]: href, 'aria-current': courant ? 'page' : undefined, ...reste });
}
