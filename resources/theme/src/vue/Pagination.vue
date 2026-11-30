<script setup lang="ts">
import { computed } from 'vue';
import { entreesPagination } from '../charte/pagination';
import LienRadiank from './LienRadiank.vue';

/**
 * Pagination (`nav.rk-pagination`) : Précédent, numéros avec ellipses, Suivant. `v-model:page` porte la page courante (1-indexée).
 * Sous 640 px, seuls Précédent, « page X sur Y » et Suivant restent visibles. Rien n'est rendu si `nombrePages` vaut 1 ou moins.
 * Avec `lien` (pagination serveur), chaque entrée est un `LienRadiank` vers `lien(page)` : le routeur de l'application navigue, et aucun événement ne part.
 */
const props = withDefaults(
  defineProps<{
    nombrePages: number;
    /** Nom accessible de la `nav`. */
    libelle?: string | undefined;
    /** Mode lien : adresse de chaque page. */
    lien?: ((page: number) => string) | undefined;
    /** Texte du bouton ou lien Précédent. */
    libellePrecedent?: string | undefined;
    /** Texte du bouton ou lien Suivant. */
    libelleSuivant?: string | undefined;
    /** Résumé affiché sous 640 px (« Page X sur Y »). */
    libelleResume?: ((courante: number, total: number) => string) | undefined;
    /** Nom accessible de chaque numéro de page. */
    libellePage?: ((page: number) => string) | undefined;
  }>(),
  {
    libelle: 'Pagination',
    lien: undefined,
    libellePrecedent: 'Précédent',
    libelleSuivant: 'Suivant',
    libelleResume: (courante: number, total: number) => `Page ${courante} sur ${total}`,
    libellePage: (p: number) => `Page ${p}`,
  },
);
const page = defineModel<number>('page', { default: 1 });

const courante = computed(() => Math.min(Math.max(Math.trunc(page.value), 1), Math.max(props.nombrePages, 1)));
const entrees = computed(() => entreesPagination(courante.value, props.nombrePages));
const precedente = computed(() => Math.max(courante.value - 1, 1));
const suivante = computed(() => Math.min(courante.value + 1, props.nombrePages));

function aller(cible: number): void {
  if (props.lien === undefined && cible !== courante.value) page.value = cible;
}
/** Un lien désactivé garde son adresse (le routeur en a besoin) mais ne navigue pas. */
function bloquer(e: Event): void {
  e.preventDefault();
}
</script>
<template>
  <nav v-if="nombrePages > 1" class="rk-pagination" :aria-label="libelle">
    <ul class="rk-pagination-liste">
      <li>
        <LienRadiank v-if="lien" :href="lien(precedente)" class="rk-pagination-lien rk-pagination-precedent" :aria-disabled="courante <= 1 ? 'true' : undefined" :tabindex="courante <= 1 ? -1 : undefined" :actif="false" @click="courante <= 1 && bloquer($event)">{{ libellePrecedent }}</LienRadiank>
        <button v-else type="button" class="rk-pagination-lien rk-pagination-precedent" :disabled="courante <= 1" @click="aller(precedente)">{{ libellePrecedent }}</button>
      </li>
      <li class="rk-pagination-resume">{{ libelleResume(courante, nombrePages) }}</li>
      <template v-for="(e, i) in entrees" :key="e === 'ellipse' ? `ellipse-${i}` : e">
        <li v-if="e === 'ellipse'" class="rk-pagination-numero rk-pagination-ellipse" aria-hidden="true">…</li>
        <li v-else class="rk-pagination-numero">
          <LienRadiank v-if="lien" :href="lien(e)" class="rk-pagination-lien" :aria-label="libellePage(e)" :actif="e === courante">{{ e }}</LienRadiank>
          <button v-else type="button" class="rk-pagination-lien" :aria-label="libellePage(e)" :aria-current="e === courante ? 'page' : undefined" @click="aller(e)">{{ e }}</button>
        </li>
      </template>
      <li>
        <LienRadiank v-if="lien" :href="lien(suivante)" class="rk-pagination-lien rk-pagination-suivant" :aria-disabled="courante >= nombrePages ? 'true' : undefined" :tabindex="courante >= nombrePages ? -1 : undefined" :actif="false" @click="courante >= nombrePages && bloquer($event)">{{ libelleSuivant }}</LienRadiank>
        <button v-else type="button" class="rk-pagination-lien rk-pagination-suivant" :disabled="courante >= nombrePages" @click="aller(suivante)">{{ libelleSuivant }}</button>
      </li>
    </ul>
  </nav>
</template>
