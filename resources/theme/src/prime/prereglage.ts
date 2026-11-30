/**
 * Préréglage PrimeVue 4 : associe les jetons sémantiques de PrimeVue aux variables CSS du thème (`src/css/charte.css`).
 * Aucune couleur brute : les variables changent avec `data-theme`, le préréglage est donc identique en clair et en sombre.
 *
 * Usage (l'application fournit `primevue` et `@primevue/themes`) :
 *   const Radiank = definePreset(Aura, prereglageRadiank);
 *   app.use(PrimeVue, { theme: { preset: Radiank, options: { darkModeSelector: '.dark' } } });
 * `darkModeSelector: '.dark'` suppose `useThemeRadiank({ avecClasseDark: true })`.
 * L'objet est un simple objet typé localement : ce fichier n'importe aucun paquet.
 */

/** Une valeur du préréglage : toujours une variable CSS sans repli. */
export type VariableCss = `var(--${string})`;
export type JetonsPrime = { readonly [cle: string]: VariableCss | JetonsPrime };
export type PrereglagePrime = JetonsPrime;

const v = (nom: string): VariableCss => `var(--${nom})`;

/** Palette PrimeVue (50 à 950) bâtie sur deux variables : un fond doux pour les teintes claires, la teinte pleine ensuite. */
function palette(fond: string, plein: string): JetonsPrime {
  const clair = [50, 100, 200];
  const pleines = [300, 400, 500, 600, 700, 800, 900, 950];
  return Object.fromEntries([...clair.map((n) => [String(n), v(fond)]), ...pleines.map((n) => [String(n), v(plein)])]);
}

/** Échelle `surface` : en clair, du fond de carte vers le texte ; en sombre PrimeVue l'inverse (0 = texte, 950 = fond). */
const SURFACE_CLAIR: readonly string[] = ['surface', 'surface-2', 'survol', 'bord', 'bord-champ', 'faible', 'faible', 'doux', 'doux', 'texte', 'texte', 'texte'];
const SURFACE_SOMBRE: readonly string[] = ['texte', 'texte', 'texte', 'doux', 'doux', 'faible', 'faible', 'bord-champ', 'bord', 'survol', 'surface', 'fond'];
const PALIERS = ['0', '50', '100', '200', '300', '400', '500', '600', '700', '800', '900', '950'] as const;
const echelle = (noms: readonly string[]): JetonsPrime => Object.fromEntries(PALIERS.map((p, i) => [p, v(noms[i] ?? 'texte')]));

/** Jetons qui ne dépendent pas du mode ; `light` et `dark` portent le même objet, les variables font la différence. */
const schema = (surface: readonly string[]): JetonsPrime => ({
  primary: { color: v('accent'), contrastColor: v('sur-accent'), hoverColor: v('accent'), activeColor: v('accent') },
  highlight: { background: v('accent-fond'), focusBackground: v('accent-fond'), color: v('texte'), focusColor: v('texte') },
  surface: echelle(surface),
  text: { color: v('texte'), hoverColor: v('texte'), mutedColor: v('doux'), hoverMutedColor: v('texte') },
  mask: { background: v('voile'), color: v('texte') },
  content: { background: v('surface'), hoverBackground: v('survol'), borderColor: v('bord'), color: v('texte'), hoverColor: v('texte') },
  formField: {
    background: v('surface'),
    disabledBackground: v('surface-2'),
    filledBackground: v('surface-2'),
    filledHoverBackground: v('survol'),
    filledFocusBackground: v('surface-2'),
    borderColor: v('bord-champ'),
    hoverBorderColor: v('accent'),
    focusBorderColor: v('accent'),
    invalidBorderColor: v('danger'),
    color: v('texte'),
    disabledColor: v('faible'),
    placeholderColor: v('faible'),
    invalidPlaceholderColor: v('danger'),
    floatLabelColor: v('faible'),
    floatLabelFocusColor: v('accent'),
    floatLabelActiveColor: v('faible'),
    floatLabelInvalidColor: v('danger'),
    iconColor: v('doux'),
  },
  overlay: {
    select: { background: v('surface'), borderColor: v('bord-verre'), color: v('texte') },
    popover: { background: v('surface'), borderColor: v('bord-verre'), color: v('texte') },
    modal: { background: v('surface'), borderColor: v('bord-verre'), color: v('texte') },
  },
  list: {
    option: {
      focusBackground: v('survol'),
      selectedBackground: v('accent-fond'),
      selectedFocusBackground: v('accent-fond'),
      color: v('texte'),
      focusColor: v('texte'),
      selectedColor: v('texte'),
      selectedFocusColor: v('texte'),
      icon: { color: v('doux'), focusColor: v('texte') },
    },
    optionGroup: { background: v('surface'), color: v('doux') },
  },
  navigation: {
    item: {
      focusBackground: v('survol'),
      activeBackground: v('accent-fond'),
      color: v('texte'),
      focusColor: v('texte'),
      activeColor: v('texte'),
      icon: { color: v('doux'), focusColor: v('texte'), activeColor: v('accent') },
    },
    submenuLabel: { background: v('surface'), color: v('doux') },
    submenuIcon: { color: v('doux'), focusColor: v('texte'), activeColor: v('accent') },
  },
});

/**
 * Bouton primaire aligné sur le thème : aplat d'encre (`--action`, `--action-survol` au survol, `--action-presse` à l'appui), bordure de
 * la même encre, texte `--sur-action`. `primary` reste l'or du texte (`--accent`) pour les liens et le texte d'accent des autres composants.
 * Les jetons sont posés hors `colorScheme` (`@primeuix/themes`) et dans `colorScheme.light` et `dark` (`@primevue/themes` 4.2, dont
 * Aura y range les siens) : les variables portent déjà le mode.
 */
const BOUTON_PRIMAIRE: JetonsPrime = {
  background: v('action'),
  hoverBackground: v('action-survol'),
  activeBackground: v('action-presse'),
  borderColor: v('action'),
  hoverBorderColor: v('action-survol'),
  activeBorderColor: v('action-presse'),
  color: v('sur-action'),
  hoverColor: v('sur-action'),
  activeColor: v('sur-action'),
  focusRing: { color: v('focus') },
};
const bouton: JetonsPrime = { root: { primary: BOUTON_PRIMAIRE } };

export const prereglageRadiank: PrereglagePrime = {
  // Les teintes d'état remplacent les palettes de gravité de PrimeVue (danger = red, succès = green, alerte = orange).
  primitive: {
    red: palette('danger-fond', 'danger'),
    green: palette('succes-fond', 'succes'),
    orange: palette('alerte-fond', 'alerte'),
  },
  semantic: {
    transitionDuration: v('duree-normale'),
    focusRing: { color: v('focus') },
    primary: palette('accent-fond', 'accent'),
    formField: { borderRadius: v('rayon-controle'), paddingX: v('espace-3'), paddingY: v('espace-2') },
    content: { borderRadius: v('rayon-carte') },
    overlay: {
      select: { borderRadius: v('rayon-controle'), shadow: v('ombre-flottante') },
      popover: { borderRadius: v('rayon-carte'), shadow: v('ombre-flottante') },
      modal: { borderRadius: v('rayon-carte'), shadow: v('ombre-flottante') },
      navigation: { shadow: v('ombre-flottante') },
    },
    colorScheme: { light: schema(SURFACE_CLAIR), dark: schema(SURFACE_SOMBRE) },
  },
  components: {
    button: { ...bouton, colorScheme: { light: bouton, dark: bouton } },
  },
};
