import { createElement, useId, type CSSProperties, type ElementType, type ReactNode } from 'react';
import { IconeApp, Pictogramme } from './Pictogramme';
import { classes } from './types';

const MOTS_CLES = /^(?:ok|avert|erreur|cat-[1-5])$/;
// Balises qu'un nom accessible change en région ou en repère ; une autre balise (div, li) ne prend pas de nom.
// Un composant passé dans `as` choisit lui-même sa balise : il reçoit le nom, comme avant.
const BALISES_NOMMEES = new Set(['section', 'article', 'aside', 'nav', 'form']);

export interface CarteProps {
  titre?: string | undefined;
  icone?: ReactNode | undefined;
  /** Mot-clé de la charte (`ok`, `avert`, `erreur`, `cat-1` à `cat-5`) ou couleur CSS posée dans `--encoche`. La couleur ne dit jamais seule la catégorie. */
  encoche?: string | undefined;
  as?: ElementType | undefined;
  /** Niveau du titre : `h2` par défaut (le `h1` appartient à l'en-tête de page). */
  niveauTitre?: 2 | 3 | 4 | 5 | 6 | undefined;
  /** Contenu aligné à droite de l'en-tête de la carte. */
  enteteDroite?: ReactNode | undefined;
  className?: string | undefined;
  style?: CSSProperties | undefined;
  id?: string | undefined;
  children?: ReactNode | undefined;
}

/** Carte à encoche optionnelle. L'encoche `avert` ajoute un triangle d'alerte décoratif dans l'en-tête (l'alerte ne tient pas à la seule couleur). */
export function Carte({ titre, icone, encoche, as: Balise = 'section', niveauTitre = 2, enteteDroite, className, style, id, children }: CarteProps) {
  const idTitre = `carte-${useId().replaceAll(':', '')}`;
  const motCle = encoche !== undefined && MOTS_CLES.test(encoche);
  const classeEncoche = encoche ? (motCle ? `encoche encoche-${encoche}` : 'encoche') : undefined;
  const styleFinal = encoche && !motCle ? ({ '--encoche': encoche, ...style } as CSSProperties) : style;
  const alerte = encoche === 'avert';
  const nommee = typeof Balise !== 'string' || BALISES_NOMMEES.has(Balise);
  return (
    <Balise
      id={id} className={classes('carte', classeEncoche, className)} style={styleFinal}
      aria-labelledby={titre && nommee ? idTitre : undefined}
    >
      {(titre || icone || alerte || enteteDroite) && (
        <div className="rk-carte-entete">
          {icone && <IconeApp icone={icone} />}
          {titre && createElement(`h${String(niveauTitre)}`, { id: idTitre, className: 'rk-carte-titre' }, titre)}
          {alerte && <span className="rk-carte-alerte"><Pictogramme nom="alerte" /></span>}
          {enteteDroite && <div className="rk-carte-droite">{enteteDroite}</div>}
        </div>
      )}
      {children}
    </Balise>
  );
}
