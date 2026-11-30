import { LienRadiank } from './lien';
import { Pictogramme } from './Pictogramme';
import { classes } from './types';

export interface IndicateurNotificationsProps {
  /** Nombre de notifications ; la pastille n'apparaît qu'au-dessus de 0 et affiche « 99+ » au-delà de 99. */
  nombre?: number | undefined;
  /** La pastille passe en couleur d'erreur. */
  critique?: boolean | undefined;
  /** Rendu en lien (`LienRadiank`) ; absent, un `<button>` qui appelle `onOuvrir`. */
  href?: string | undefined;
  /** Nom accessible sans notification. */
  libelle?: string | undefined;
  /** Nom accessible avec `n` notifications. */
  libelleNombre?: ((nombre: number) => string) | undefined;
  /** Clic sur le bouton (sans `href`), avec le bouton cliqué. */
  onOuvrir?: ((declencheur: HTMLElement) => void) | undefined;
}

const libelleNombreParDefaut = (n: number): string => (n === 1 ? '1 notification' : `${String(n)} notifications`);

/**
 * Indicateur de notifications : un bouton-icône discret (cloche) à la hauteur de contrôle, avec une pastille de compteur en haut à droite
 * quand `nombre > 0`. Le nom accessible porte le nombre ; la pastille est masquée aux lecteurs d'écran.
 */
export function IndicateurNotifications({ nombre = 0, critique = false, href, libelle = 'Notifications', libelleNombre = libelleNombreParDefaut, onOuvrir }: IndicateurNotificationsProps) {
  const nom = nombre > 0 ? libelleNombre(nombre) : libelle;
  const contenu = (
    <>
      <Pictogramme nom="cloche" />
      {nombre > 0 && (
        <span className={classes('rk-notifications-pastille', critique && 'rk-critique')} aria-hidden="true">
          {nombre > 99 ? '99+' : nombre}
        </span>
      )}
    </>
  );
  if (href) {
    return (
      <LienRadiank href={href} className="rk-bouton-icone rk-notifications" aria-label={nom}>
        {contenu}
      </LienRadiank>
    );
  }
  return (
    <button type="button" className="rk-bouton-icone rk-notifications" aria-label={nom} onClick={(e) => onOuvrir?.(e.currentTarget)}>
      {contenu}
    </button>
  );
}
