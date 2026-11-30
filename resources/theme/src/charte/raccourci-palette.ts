import { champDeSaisie, raccourci, type ToucheClavier } from './clavier';

/**
 * Vrai pour ⌘K (Meta+K) ou Ctrl+K, sans Alt ni Maj. Ignoré quand le focus (`actif`) est dans un champ éditable
 * (champ, zone de texte, liste native, contenu éditable), sauf s'il est dans la palette elle-même (`.rk-palette`) : ⌘K y referme la palette.
 */
export function estRaccourciPalette(touche: ToucheClavier, actif: Element | null): boolean {
  if (!raccourci(touche, 'mod+k', { mac: true }) && !raccourci(touche, 'mod+k', { mac: false })) return false;
  return !champDeSaisie(actif) || actif?.closest('.rk-palette') != null;
}
