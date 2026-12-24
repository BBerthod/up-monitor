import { useCallback, useEffect, useImperativeHandle, useRef, useState, type Ref } from 'react';
import { Pictogramme } from './Pictogramme';
import { classes } from './types';

export interface PaveCodeHandle {
  /** Efface la saisie. */
  reinitialiser: () => void;
  /** Erreur de saisie : vibration discrète, secousse, saisie remise à zéro. */
  echec: () => void;
}

export interface PaveCodeProps {
  longueur?: number | undefined;
  desactive?: boolean | undefined;
  libelle?: string | undefined;
  /** Nom accessible de la touche qui efface le dernier chiffre (« Effacer le dernier chiffre » par défaut). */
  libelleEffacer?: string | undefined;
  /** Annonce `aria-live` de la progression (« 3 chiffres saisis sur 6 » par défaut). */
  libelleSaisie?: ((saisis: number, total: number) => string) | undefined;
  /** Appelé à la dernière position avec le code. */
  onComplet?: ((code: string) => void) | undefined;
  ref?: Ref<PaveCodeHandle> | undefined;
}

const CHIFFRES = ['1', '2', '3', '4', '5', '6', '7', '8', '9'];

/** Pavé numérique pour un code (PIN, verrou). Saisie au pavé ou au clavier. */
export function PaveCode({ longueur = 6, desactive = false, libelle, libelleEffacer = 'Effacer le dernier chiffre', libelleSaisie = (s, t) => `${String(s)} chiffre${s > 1 ? 's' : ''} saisi${s > 1 ? 's' : ''} sur ${String(t)}`, onComplet, ref }: PaveCodeProps) {
  const [saisie, setSaisie] = useState('');
  const [secoue, setSecoue] = useState(false);
  const valeur = useRef('');
  const minuteur = useRef<ReturnType<typeof setTimeout> | undefined>(undefined);
  const etat = useRef({ desactive, longueur, onComplet });
  etat.current = { desactive, longueur, onComplet };

  const maj = useCallback((suivant: string) => {
    valeur.current = suivant;
    setSaisie(suivant);
  }, []);
  const ajouter = useCallback(
    (c: string) => {
      const { desactive: bloque, longueur: n, onComplet: fin } = etat.current;
      if (bloque || valeur.current.length >= n) return;
      maj(valeur.current + c);
      if (valeur.current.length === n) fin?.(valeur.current);
    },
    [maj],
  );
  const effacer = useCallback(() => {
    if (!etat.current.desactive) maj(valeur.current.slice(0, -1));
  }, [maj]);

  useImperativeHandle(
    ref,
    () => ({
      reinitialiser: () => maj(''),
      echec: () => {
        if (typeof navigator !== 'undefined') navigator.vibrate?.([60, 40, 60]);
        setSecoue(true);
        maj('');
        clearTimeout(minuteur.current);
        minuteur.current = setTimeout(() => setSecoue(false), 400);
      },
    }),
    [maj],
  );

  useEffect(() => {
    const surTouche = (e: KeyboardEvent): void => {
      const cible = e.target;
      if (cible instanceof HTMLElement && (cible.tagName === 'INPUT' || cible.tagName === 'TEXTAREA')) return;
      if (e.metaKey || e.ctrlKey || e.altKey) return;
      if (/^\d$/.test(e.key)) ajouter(e.key);
      else if (e.key === 'Backspace') effacer();
    };
    window.addEventListener('keydown', surTouche);
    return () => {
      window.removeEventListener('keydown', surTouche);
      clearTimeout(minuteur.current);
    };
  }, [ajouter, effacer]);

  const n = saisie.length;
  return (
    <div className="rk-pave" role="group" aria-label={libelle ?? `Code à ${String(longueur)} chiffres`}>
      <div className={classes('rk-pave-points', secoue && 'rk-secousse')} aria-hidden="true">
        {Array.from({ length: longueur }, (_, i) => (
          <span key={i} className="rk-pave-point" data-point={i < n ? 'plein' : 'vide'} />
        ))}
      </div>
      <p className="rk-sr" aria-live="polite">
        {libelleSaisie(n, longueur)}
      </p>
      <div className="rk-pave-touches">
        {CHIFFRES.map((c) => (
          <button key={c} type="button" className="rk-pave-touche" data-touche={c} disabled={desactive} onClick={() => ajouter(c)}>
            {c}
          </button>
        ))}
        <span aria-hidden="true" />
        <button type="button" className="rk-pave-touche" data-touche="0" disabled={desactive} onClick={() => ajouter('0')}>
          0
        </button>
        <button type="button" className="rk-pave-touche rk-pave-efface" data-touche="effacer" aria-label={libelleEffacer} disabled={desactive} onClick={effacer}>
          <Pictogramme nom="efface" />
        </button>
      </div>
    </div>
  );
}
