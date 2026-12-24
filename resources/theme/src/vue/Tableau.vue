<script setup lang="ts" generic="T">
import type { CleTableau, ColonneTableau, TriTableau } from './types';

// Tri contrôlé : l'application met à jour les props et l'ordre des lignes.
// Props déclarées ici et non importées : le compilateur Vue n'a pas à charger TypeScript. Reprend `TableauProps<T>` (./types), vérifié par tests/vue/props-locales.test.ts.
const props = withDefaults(defineProps<{
  colonnes: readonly ColonneTableau[];
  lignes: readonly T[];
  cleLigne: ((ligne: T) => CleTableau) | Extract<keyof T, string>;
  libelle: string;
  tri?: TriTableau | null | undefined;
  legende?: string | undefined;
  legendeVisible?: boolean | undefined;
  compact?: boolean | undefined;
  collant?: boolean | undefined;
  premiereCollante?: boolean | undefined;
  hauteurMax?: string | undefined;
  largeurMin?: string | undefined;
  disposition?: 'auto' | 'fixe' | undefined;
  empilerMobile?: boolean | undefined;
  chargement?: boolean | undefined;
  lignesSquelette?: number | undefined;
  vide?: string | undefined;
  selection?: readonly CleTableau[] | undefined;
  ligneCliquable?: boolean | undefined;
}>(), {
  compact: false, collant: false, premiereCollante: false, empilerMobile: false, chargement: false, lignesSquelette: 5,
  legendeVisible: false, ligneCliquable: false, vide: 'Aucune donnée',
});
defineSlots<{
  [nom: `cellule-${string}`]: (props: { ligne: T; valeur: unknown }) => unknown;
  pied?: () => unknown;
  totaux?: () => unknown;
}>();
const emit = defineEmits<{ 'update:tri': [tri: TriTableau | null]; ligne: [ligne: T] }>();
const cle = (ligne: T): CleTableau => typeof props.cleLigne === 'function' ? props.cleLigne(ligne) : ligne[props.cleLigne] as CleTableau;
const valeur = (ligne: T, champ: string): unknown => ligne[champ as keyof T];
// Empilé, les éléments du tableau passent en `display: block` : les rôles explicites gardent la sémantique de tableau aux lecteurs d'écran.
const role = (nom: string): string | undefined => props.empilerMobile ? nom : undefined;
const libelleDe = (colonne: ColonneTableau): string | undefined => props.empilerMobile ? colonne.libelle : undefined;
const classes = (colonne: ColonneTableau) => ({ 'rk-col-num': colonne.numerique, 'rk-col-droite': colonne.alignement === 'droite', 'rk-col-principale': colonne.principale, 'rk-col-collante': colonne.collante });
function trier(champ: string): void {
  emit('update:tri', props.tri?.cle !== champ ? { cle: champ, sens: 'asc' } : props.tri.sens === 'asc' ? { cle: champ, sens: 'desc' } : null);
}
function activer(e: Event, ligne: T): void {
  if (!props.ligneCliquable || (e.target as Element).closest('a, button, input, select, textarea, [contenteditable], [role="button"], [role="link"]')) return;
  if (e instanceof KeyboardEvent) {
    if (e.key !== 'Enter' || e.target !== e.currentTarget) return;
    e.preventDefault();
  }
  emit('ligne', ligne);
}
</script>

<template>
  <div>
    <div :style="{ '--tableau-hauteur-max': hauteurMax }" class="rk-tableau-cadre" tabindex="0" role="region" :aria-label="libelle" :aria-busy="chargement">
      <table class="rk-tableau" :class="{ 'rk-tableau-compact': compact, 'rk-tableau-collant': collant, 'rk-tableau--premiere-collante': premiereCollante, 'rk-tableau--fixe': disposition === 'fixe', 'rk-tableau--empile': empilerMobile }" :style="{ '--rk-tableau-largeur-min': largeurMin }" :role="role('table')">
        <caption v-if="legende" :class="{ 'rk-tableau-legende-masquee': !legendeVisible }">{{ legende }}</caption>
        <thead :role="role('rowgroup')"><tr :role="role('row')">
          <th v-for="colonne in colonnes" :key="colonne.cle" scope="col" :role="role('columnheader')" :class="classes(colonne)" :style="{ width: colonne.largeur }" :aria-sort="colonne.triable ? tri?.cle === colonne.cle ? tri.sens === 'asc' ? 'ascending' : 'descending' : 'none' : undefined">
            <button v-if="colonne.triable" type="button" class="rk-tri" @click="trier(colonne.cle)">
              {{ colonne.libelle }}<svg class="rk-tri-chevron" aria-hidden="true" width="12" height="12" viewBox="0 0 12 12" fill="none" stroke="currentColor"><path d="m3 4.5 3 3 3-3" /></svg>
            </button>
            <template v-else>{{ colonne.libelle }}</template>
          </th>
        </tr></thead>
        <tbody :role="role('rowgroup')">
          <template v-if="chargement">
            <tr v-for="n in lignesSquelette" :key="n" class="rk-tableau-squelette" aria-hidden="true" :role="role('row')"><td v-for="colonne in colonnes" :key="colonne.cle" :class="classes(colonne)" :role="role('cell')" :data-libelle="libelleDe(colonne)"><span /></td></tr>
          </template>
          <tr v-else-if="lignes.length === 0" :role="role('row')"><td class="rk-tableau-vide" :role="role('cell')" :colspan="colonnes.length"><span class="rk-tableau-vide-message">{{ vide }}</span></td></tr>
          <template v-else>
            <tr v-for="ligne in lignes" :key="cle(ligne)" :role="role('row')" :aria-selected="selection ? selection.includes(cle(ligne)) : undefined" :class="{ 'rk-ligne-lien': ligneCliquable }" :tabindex="ligneCliquable ? 0 : undefined" @click="activer($event, ligne)" @keydown="activer($event, ligne)">
              <td v-for="colonne in colonnes" :key="colonne.cle" :class="classes(colonne)" :role="role('cell')" :data-libelle="libelleDe(colonne)"><span v-if="colonne.tronquee" class="rk-cellule-tronquee" :style="{ maxWidth: colonne.largeur ?? '20rem' }"><slot :name="`cellule-${colonne.cle}`" :ligne="ligne" :valeur="valeur(ligne, colonne.cle)">{{ valeur(ligne, colonne.cle) }}</slot></span><slot v-else :name="`cellule-${colonne.cle}`" :ligne="ligne" :valeur="valeur(ligne, colonne.cle)">{{ valeur(ligne, colonne.cle) }}</slot></td>
            </tr>
          </template>
        </tbody>
        <tfoot v-if="$slots.totaux" :role="role('rowgroup')"><slot name="totaux" /></tfoot>
      </table>
    </div>
    <div v-if="$slots.pied" class="rk-tableau-pied"><slot name="pied" /></div>
  </div>
</template>
