import type { ReactNode } from 'react';
import { Bouton, type BoutonProps } from './Bouton';
import { classes } from './types';

export type BoutonFournisseurProps = Omit<BoutonProps, 'variante' | 'taille' | 'bloc' | 'iconeAvant' | 'iconeApres'> & {
  /** Pictogramme de 20 px devant le libellé. */
  icone?: ReactNode;
};

/**
 * Bouton secondaire pleine largeur, de 44 px, pour une autre méthode de connexion : fournisseur d'identité, lien magique, clé d'accès.
 * `href` en fait un lien ; `charge` et `desactive` suivent `Bouton`.
 */
export function BoutonFournisseur({ icone, className, ...reste }: BoutonFournisseurProps) {
  return <Bouton {...reste} variante="secondaire" taille="large" bloc iconeAvant={icone} className={classes('rk-bouton-fournisseur', className)} />;
}
