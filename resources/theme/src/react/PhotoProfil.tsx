import { useEffect, useId, useState } from 'react';
import { classes } from './types';

export interface PhotoProfilProps {
  nom?: string | undefined;
  initiales?: string | undefined;
  taille?: number | undefined;
  src?: string | null | undefined;
  enLigne?: boolean | undefined;
  /** Version de 32 px ; par défaut vraie quand `taille` vaut 32 ou moins. */
  compacte?: boolean | undefined;
  /** Nom accessible ; absent, la photo est décorative. */
  libelle?: string | undefined;
}

/** Photo de profil ronde (anneau et pastille « en ligne » viennent de `coque.css`). Sans photo valide, des initiales ou une silhouette stylisée. */
export function PhotoProfil({ taille = 36, src = null, enLigne = false, compacte, libelle, nom, initiales }: PhotoProfilProps) {
  const [sourceEnEchec, setSourceEnEchec] = useState<string | null>(null);
  useEffect(() => { setSourceEnEchec(null); }, [src]);
  const lettres = initiales ?? nom?.trim().split(/\s+/).slice(0, 2).map(mot => [...mot][0]).join('').toLocaleUpperCase('fr');
  const id = `photo-profil-${useId().replaceAll(':', '')}`;
  const style = taille === 36 || taille === 32 ? undefined : { width: `${String(taille)}px`, height: `${String(taille)}px` };
  return (
    <span className={classes('photo-profil', (compacte ?? taille <= 32) && 'photo-profil-compacte')} style={style} data-en-ligne={enLigne ? '' : undefined}>
      {src && src !== sourceEnEchec ? (
        <img src={src} alt={libelle ?? ''} loading="lazy" onError={() => setSourceEnEchec(src)} />
      ) : lettres ? (
        <span className="photo-profil-initiales" role={libelle ? 'img' : undefined} aria-label={libelle} aria-hidden={libelle ? undefined : 'true'}>{lettres}</span>
      ) : (
        <svg viewBox="0 0 36 36" role={libelle ? 'img' : undefined} aria-label={libelle} aria-hidden={libelle ? undefined : 'true'} focusable="false">
          <defs>
            <linearGradient id={id} x1="0.15" y1="0" x2="0.85" y2="1">
              <stop offset="0" stopColor="var(--accent)" stopOpacity="0.85" />
              <stop offset="1" stopColor="var(--halo-bleu)" />
            </linearGradient>
          </defs>
          <rect width="36" height="36" fill={`url(#${id})`} />
          <circle cx="18" cy="14" r="6" fill="var(--sur-accent)" fillOpacity="0.9" />
          <path d="M6 36c1-7 6-11 12-11s11 4 12 11z" fill="var(--sur-accent)" fillOpacity="0.9" />
        </svg>
      )}
    </span>
  );
}
