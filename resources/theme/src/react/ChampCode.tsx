import { useId, useRef, type ChangeEvent, type ClipboardEvent, type KeyboardEvent } from 'react';
import { borner, chiffres, ecrire, etiquetteCase, lireSaisie, retirer } from '../charte/champ-code';

export interface ChampCodeProps {
  /** Nom accessible du groupe de cases. */
  libelle: string;
  /** Les chiffres saisis (au plus `longueur`). */
  valeur?: string;
  onChange?: (valeur: string) => void;
  /** Reçoit le code quand toutes les cases sont remplies. */
  onComplet?: (code: string) => void;
  /** Nombre de cases (6 par défaut). */
  longueur?: number;
  erreur?: string | undefined;
  desactive?: boolean | undefined;
  /** Gabarit de l'étiquette d'une case : `{n}` rang (à partir de 1), `{total}` nombre de cases. */
  libelleCase?: string;
  /** Place le focus sur la première case au montage. */
  autoFocus?: boolean | undefined;
}

/**
 * Code à usage unique en `longueur` cases : vérification d'adresse, double authentification. Les cases forment un groupe nommé par `libelle`.
 * Seule la première case porte `autoComplete="one-time-code"`. Un collage ou une saisie semi-automatique se répartit à partir de la case active.
 */
export function ChampCode({ libelle, valeur = '', onChange, onComplet, longueur = 6, erreur, desactive, libelleCase = 'Chiffre {n} sur {total}', autoFocus }: ChampCodeProps) {
  const identifiant = `code-${useId()}`;
  const total = borner(longueur);
  const cases = useRef<(HTMLInputElement | null)[]>([]);

  const appliquer = (nouvelle: string, focus: number): void => {
    onChange?.(nouvelle);
    if (nouvelle !== valeur && nouvelle.length === total) onComplet?.(nouvelle);
    cases.current[focus]?.focus();
  };
  const saisir = (index: number, e: ChangeEvent<HTMLInputElement>): void => {
    const brut = e.target.value;
    const ancien = valeur[index] ?? '';
    const texte = lireSaisie(brut, ancien);
    if (brut === '' && ancien !== '') appliquer(retirer(valeur, index), index);
    else if (texte !== '') {
      const suite = ecrire(valeur, index, texte, total);
      appliquer(suite.valeur, suite.focus);
    }
  };
  const coller = (index: number, e: ClipboardEvent<HTMLInputElement>): void => {
    e.preventDefault();
    const texte = chiffres(e.clipboardData.getData('text'));
    if (texte === '') return;
    const suite = ecrire(valeur, index, texte, total);
    appliquer(suite.valeur, suite.focus);
  };
  const touche = (index: number, e: KeyboardEvent<HTMLInputElement>): void => {
    if (e.metaKey || e.ctrlKey || e.altKey) return;
    const present = index < valeur.length;
    if (e.key === 'Backspace') {
      if (present) { e.preventDefault(); appliquer(retirer(valeur, index), index); }
      else if (index > 0) { e.preventDefault(); appliquer(retirer(valeur, index - 1), index - 1); }
    } else if (e.key === 'Delete' && present) {
      e.preventDefault();
      appliquer(retirer(valeur, index), index);
    } else if (e.key === 'ArrowLeft' && index > 0) {
      e.preventDefault();
      cases.current[index - 1]?.focus();
    } else if (e.key === 'ArrowRight' && index < total - 1) {
      e.preventDefault();
      cases.current[index + 1]?.focus();
    }
  };

  return <div className="rk-champ rk-code" role="group" aria-labelledby={`${identifiant}-libelle`} aria-describedby={erreur ? `${identifiant}-erreur` : undefined}>
    <span id={`${identifiant}-libelle`} className="rk-champ-libelle">{libelle}</span>
    <div className="rk-code-cases">
      {Array.from({ length: total }, (_, index) => (
        <input
          key={index}
          ref={(el) => { cases.current[index] = el; }}
          type="text"
          inputMode="numeric"
          pattern="[0-9]*"
          autoComplete={index === 0 ? 'one-time-code' : 'off'}
          autoCapitalize="off"
          spellCheck={false}
          autoFocus={autoFocus && index === 0 ? true : undefined}
          className="rk-saisie rk-code-case"
          value={valeur[index] ?? ''}
          disabled={desactive}
          aria-label={etiquetteCase(libelleCase, index + 1, total)}
          aria-invalid={erreur ? true : undefined}
          onChange={(e) => saisir(index, e)}
          onPaste={(e) => coller(index, e)}
          onKeyDown={(e) => touche(index, e)}
          onFocus={(e) => e.target.select()}
        />
      ))}
    </div>
    {erreur && <p id={`${identifiant}-erreur`} className="rk-champ-erreur" role="alert">{erreur}</p>}
  </div>;
}
