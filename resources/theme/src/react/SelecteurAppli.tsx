import { SIGNES } from '../charte/logo';
import { LienRadiank } from './lien';
import { Marque } from './Marque';
import { IconeApp, Pictogramme } from './Pictogramme';
import type { ApplicationCoque, ProduitRadiank } from './types';

export interface SelecteurAppliProps {
  applications: readonly ApplicationCoque[];
  replie?: boolean | undefined;
  libelle?: string | undefined;
  libelleIndisponible?: string | undefined;
  onApplication?: ((id: string) => void) | undefined;
}

export function SelecteurAppli({
  applications,
  replie = false,
  libelle = 'Applications',
  libelleIndisponible = 'bientôt',
  onApplication
}: SelecteurAppliProps) {
  return (
    <div className="rk-applications" role="group" aria-label={libelle}>
      {applications.map((app) => {
        const mention = app.mention ?? (app.indisponible ? libelleIndisponible : undefined);
        const nom = mention ? `${app.nom}, ${mention}` : app.nom;
        const attributs = {
          className: 'menu-lien rk-application',
          'aria-current': app.courante ? 'true' as const : undefined,
          'aria-label': replie ? nom : undefined,
          title: replie ? nom : undefined
        };
        const teinte = app.teinte ?? 'ardoise';
        const contenu = <>
          <span className="rk-appli-icone" aria-hidden="true"
            style={{
              background: `color-mix(in srgb, var(--teinte-${teinte}) 10%, var(--surface))`,
              color: `var(--teinte-${teinte}-texte)`
            }}>
            {app.icone ? <IconeApp icone={app.icone} />
              : Object.hasOwn(SIGNES, app.id)
                ? <Marque produit={app.id as ProduitRadiank} variante="signe" taille={20} />
                : <Pictogramme nom="grille" />}
          </span>
          {!replie && <span className="rk-libelle">{app.nom}</span>}
          {!replie && mention && <span className="menu-compteur">{mention}</span>}
        </>;
        return app.href !== undefined && !app.indisponible
          ? <LienRadiank key={app.id} href={app.href} actif={false} {...attributs}>{contenu}</LienRadiank>
          : <button
            key={app.id} type="button"
            disabled={app.indisponible}
            aria-disabled={app.indisponible || undefined}
            {...attributs}
            onClick={() => onApplication?.(app.id)}
          >{contenu}</button>;
      })}
      <div className="rsep" role="presentation" />
    </div>
  );
}
